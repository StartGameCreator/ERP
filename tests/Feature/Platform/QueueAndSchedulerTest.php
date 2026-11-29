<?php

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Modules\Identity\Jobs\PurgeExpiredTokensJob;
use App\Modules\Shared\Jobs\HeartbeatJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;
use VladimirYuldashev\LaravelQueueRabbitMQ\Queue\RabbitMQQueue;

class QueueAndSchedulerTest extends TestCase
{
    use RefreshDatabase;

    public function test_conexao_rabbitmq_esta_configurada(): void
    {
        $cfg = config('queue.connections.rabbitmq');

        $this->assertSame('rabbitmq', $cfg['driver']);
        $this->assertNotEmpty($cfg['hosts'][0]['host']);
        $this->assertSame((int) config('erp.rabbitmq.port'), (int) $cfg['hosts'][0]['port']);
        $this->assertSame(config('erp.rabbitmq.vhost'), $cfg['hosts'][0]['vhost']);
        $this->assertTrue($cfg['after_commit']);
    }

    public function test_driver_rabbitmq_esta_instalado(): void
    {
        $this->assertTrue(class_exists(RabbitMQQueue::class));
    }

    public function test_heartbeat_job_marca_o_cache(): void
    {
        (new HeartbeatJob('abc'))->handle();

        $this->assertTrue(Cache::has('queue:heartbeat:abc'));
    }

    public function test_job_de_heartbeat_vai_para_a_fila(): void
    {
        Queue::fake();
        HeartbeatJob::dispatch('xyz');

        Queue::assertPushed(HeartbeatJob::class, fn ($j) => $j->token === 'xyz');
    }

    public function test_purge_remove_somente_tokens_expirados(): void
    {
        $user = User::factory()->create();
        $user->createToken('velho', ['*'], now()->subDay());
        $user->createToken('valido', ['*'], now()->addDay());
        $user->createToken('sem-validade');

        $removed = (new PurgeExpiredTokensJob)->handle();

        $this->assertSame(1, $removed);
        $this->assertSame(['sem-validade', 'valido'], $user->tokens()->orderBy('name')->pluck('name')->all());
    }

    public function test_agendador_tem_a_limpeza_diaria(): void
    {
        Artisan::call('schedule:list');

        $output = Artisan::output();
        $this->assertStringContainsString('purge-expired-tokens', $output);
        // As colunas do schedule:list são alinhadas pelo campo mais largo (ex.: "*/5"): compara sem depender dos espaços.
        $this->assertMatchesRegularExpression('/0\s+3\s+\*\s+\*\s+\*\s+purge-expired-tokens/', $output);
        $this->assertMatchesRegularExpression('/\*\/5\s+\*\s+\*\s+\*\s+\*\s+php artisan erp:agenda:remind/', $output);
    }
}
