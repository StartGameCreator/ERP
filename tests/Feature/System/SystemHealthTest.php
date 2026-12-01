<?php

namespace Tests\Feature\System;

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\System\Services\LogReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FoundationHelpers;
use Tests\TestCase;

class SystemHealthTest extends TestCase
{
    use FoundationHelpers, RefreshDatabase;

    private string $logDir;

    protected function setUp(): void
    {
        parent::setUp();
        config(['system_monitor.cache_seconds' => 0, 'system_monitor.docker.host' => '', 'system_monitor.tcp_checks' => []]);

        $this->logDir = sys_get_temp_dir().'/erp-logs-'.bin2hex(random_bytes(4));
        mkdir($this->logDir);
        $this->app->instance(LogReader::class, new LogReader($this->logDir));
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->logDir.'/*') ?: []);
        @rmdir($this->logDir);
        parent::tearDown();
    }

    public function test_exige_autenticacao(): void
    {
        foreach (['/api/v1/system/health', '/api/v1/system/logs', '/api/v1/system/containers/abc/logs'] as $url) {
            $this->getJson($url)->assertStatus(401);
        }
    }

    public function test_somente_administrador_da_plataforma(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user, 'sanctum')->getJson('/api/v1/system/health')->assertStatus(403);

        // Mesmo com a permissão atribuída por um papel de tenant, dados de infraestrutura ficam fechados.
        $this->grant($user, ['system.monitor']);
        $this->actingAs($user, 'sanctum')->getJson('/api/v1/system/health')
            ->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');
    }

    public function test_relatorio_traz_vps_servicos_projeto_e_estado_geral(): void
    {
        $admin = User::factory()->platformAdmin()->create();

        $res = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/system/health')->assertOk();

        $res->assertJsonStructure(['data' => [
            'status' => ['level', 'issues'],
            'collected_at',
            'host' => ['available'],
            'services' => [['key', 'name', 'status', 'message', 'metrics']],
            'containers' => ['available', 'items'],
            'project' => ['laravel', 'php', 'environment', 'database', 'queue', 'migrations' => ['applied', 'pending']],
            'logs' => ['errors', 'warnings'],
        ]]);

        $this->assertContains($res->json('data.status.level'), ['operational', 'degraded', 'down']);
        $db = collect($res->json('data.services'))->firstWhere('key', 'database');
        $this->assertSame('operational', $db['status']);
        $this->assertSame(0, $res->json('data.project.migrations.pending'));
        $this->assertFalse($res->json('data.containers.available'));
        $this->assertStringContainsString('SYSTEM_MONITOR_DOCKER_HOST', $res->json('data.containers.reason'));

        if (PHP_OS_FAMILY === 'Linux') {
            // Em container, o nome da VPS vem do /etc/hostname do host montado (não do ID do container).
            file_put_contents($this->logDir.'/hostname', "srv-teste\n");
            config(['system_monitor.hostname_file' => $this->logDir.'/hostname']);
            $this->assertSame('srv-teste', $this->actingAs($admin, 'sanctum')->getJson('/api/v1/system/health')->json('data.host.hostname'));

            $this->assertTrue($res->json('data.host.available'));
            $this->assertGreaterThan(0, $res->json('data.host.memory.total_bytes'));
            $this->assertNotNull($res->json('data.host.cpu.percent'));
        }
    }

    public function test_containers_via_docker_api(): void
    {
        config(['system_monitor.docker.host' => 'tcp://docker-proxy:2375']);
        Http::fake([
            'docker-proxy:2375/v1.43/containers/json*' => Http::response([
                ['Id' => str_repeat('a', 64), 'Names' => ['/erp_app'], 'Image' => 'erp/app', 'State' => 'running',
                    'Status' => 'Up 2 hours (healthy)', 'Created' => 1764500000, 'Ports' => [], 'Labels' => ['com.docker.compose.service' => 'app']],
                ['Id' => str_repeat('b', 64), 'Names' => ['/erp_worker'], 'Image' => 'erp/app', 'State' => 'exited',
                    'Status' => 'Exited (1) 3 minutes ago', 'Created' => 1764500000, 'Ports' => [], 'Labels' => []],
            ]),
            'docker-proxy:2375/v1.43/containers/'.str_repeat('a', 64).'/stats*' => Http::response([
                'cpu_stats' => ['cpu_usage' => ['total_usage' => 300], 'system_cpu_usage' => 10000, 'online_cpus' => 2],
                'precpu_stats' => ['cpu_usage' => ['total_usage' => 100], 'system_cpu_usage' => 6000],
                'memory_stats' => ['usage' => 300 * 1024 * 1024, 'limit' => 1024 * 1024 * 1024, 'stats' => ['inactive_file' => 44 * 1024 * 1024]],
            ]),
            'docker-proxy:2375/v1.43/version' => Http::response(['Version' => '29.0.0', 'ApiVersion' => '1.52']),
        ]);

        $admin = User::factory()->platformAdmin()->create();
        $data = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/system/health')->assertOk()->json('data');

        $this->assertTrue($data['containers']['available']);
        $this->assertSame(['total' => 2, 'running' => 1, 'stopped' => 1, 'unhealthy' => 0, 'memory_bytes' => 256 * 1024 * 1024], $data['containers']['summary']);
        $app = $data['containers']['items'][0];
        $this->assertEquals(['erp_app', 'healthy', 10, 'app'], [$app['name'], $app['health'], $app['cpu_percent'], $app['service']]);
        $this->assertNotSame('operational', $data['status']['level']);
        $this->assertTrue(collect($data['status']['issues'])->contains(
            fn ($i) => $i['severity'] === 'degraded' && str_contains($i['message'], 'erp_worker')
        ));
    }

    public function test_docker_fora_do_ar_nao_derruba_o_painel(): void
    {
        config(['system_monitor.docker.host' => 'tcp://docker-proxy:2375']);
        Http::fake(['*' => Http::response('', 500)]);

        $admin = User::factory()->platformAdmin()->create();
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/system/health')->assertOk()
            ->assertJsonPath('data.containers.available', false);
    }

    public function test_logs_do_laravel_agrupados_filtrados_e_mascarados(): void
    {
        $now = now()->format('Y-m-d H:i:s');
        file_put_contents($this->logDir.'/laravel.log', implode("\n", [
            "[{$now}] testing.INFO: Usuário entrou",
            "[{$now}] testing.ERROR: Falha ao conectar password=SuperSecreta123 {\"exception\":\"x\"}",
            '#0 /app/Foo.php(10): bar()',
            '#1 {main}',
            "[{$now}] testing.WARNING: Fila lenta Authorization: Bearer abcdefghijklmnopqrstuvwxyz",
            '',
        ]));

        $admin = User::factory()->platformAdmin()->create();
        $data = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/system/logs?level=warning')->assertOk()->json('data');

        $this->assertSame('laravel.log', $data['file']);
        $this->assertSame(['info' => 1, 'error' => 1, 'warning' => 1], $data['counts']);
        $this->assertCount(2, $data['entries']);
        [$warning, $error] = $data['entries'];   // mais recente primeiro
        $this->assertSame('warning', $warning['level']);
        $this->assertStringNotContainsString('abcdefghijklmnop', $warning['message']);
        $this->assertSame('error', $error['level']);
        $this->assertStringNotContainsString('SuperSecreta123', $error['message']);
        $this->assertStringContainsString('#1 {main}', $error['context']);

        $search = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/system/logs?search=entrou')->json('data.entries');
        $this->assertCount(1, $search);

        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/system/logs?level=verbose')->assertStatus(422);

        $log = collect($this->actingAs($admin, 'sanctum')->getJson('/api/v1/system/health')->json('data.services'))->firstWhere('key', 'log');
        $this->assertSame('degraded', $log['status']);
    }

    public function test_logs_de_container_sao_demultiplexados_mascarados_e_auditados(): void
    {
        config(['system_monitor.docker.host' => 'tcp://docker-proxy:2375']);
        $frame = fn (int $stream, string $text) => chr($stream)."\0\0\0".pack('N', strlen($text)).$text;
        Http::fake([
            'docker-proxy:2375/v1.43/containers/erp_app/logs*' => Http::response(
                $frame(1, "2026-11-30T09:30:12.000000000Z servidor iniciado\n").
                $frame(2, "2026-11-30T09:30:13.000000000Z erro DB_PASSWORD=abc123 na conexão\n")
            ),
            'docker-proxy:2375/v1.43/containers/sumiu/logs*' => Http::response(['message' => 'No such container'], 404),
        ]);

        $admin = User::factory()->platformAdmin()->create();
        $lines = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/system/containers/erp_app/logs?tail=50')
            ->assertOk()->json('data.lines');

        $this->assertSame(['stdout', 'stderr'], array_column($lines, 'stream'));
        $this->assertSame('servidor iniciado', $lines[0]['message']);
        $this->assertStringNotContainsString('abc123', $lines[1]['message']);
        $this->assertTrue(AuditLog::where('event', 'system.container_logs.viewed')->exists());

        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/system/containers/sumiu/logs')->assertStatus(404);
    }
}
