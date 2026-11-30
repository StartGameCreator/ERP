<?php

namespace Tests\Feature\Platform;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Yaml\Yaml;
use Tests\Concerns\FoundationHelpers;
use Tests\TestCase;

class ObservabilityAndDocsTest extends TestCase
{
    use FoundationHelpers, RefreshDatabase;

    public function test_falha_de_login_vai_para_o_log_de_seguranca(): void
    {
        $dir = storage_path('framework/testing/logs-'.uniqid());
        File::ensureDirectoryExists($dir);
        config(['logging.channels.security.path' => $dir.'/security.log']);
        Log::forgetChannel('security');
        User::factory()->create(['email' => 'ana@example.com']);

        $this->spa()->postJson('/api/v1/auth/login', ['email' => 'ana@example.com', 'password' => 'errada'])->assertStatus(401);

        $files = glob($dir.'/security*.log');
        $this->assertNotEmpty($files);
        $content = file_get_contents($files[0]);
        $this->assertStringContainsString('auth.login_failed', $content);
        $this->assertStringNotContainsString('errada', $content); // nunca registrar a senha
        File::deleteDirectory($dir);
    }

    public function test_acesso_negado_vai_para_o_log_de_seguranca(): void
    {
        $dir = storage_path('framework/testing/logs-'.uniqid());
        File::ensureDirectoryExists($dir);
        config(['logging.channels.security.path' => $dir.'/security.log']);
        Log::forgetChannel('security');
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')->getJson('/api/v1/audit-logs')->assertStatus(403);

        $this->assertStringContainsString('http.403', file_get_contents(glob($dir.'/security*.log')[0]));
        File::deleteDirectory($dir);
    }

    public function test_eventos_de_auditoria_sao_espelhados_no_canal_audit(): void
    {
        $dir = storage_path('framework/testing/logs-'.uniqid());
        File::ensureDirectoryExists($dir);
        config(['logging.channels.audit.path' => $dir.'/audit.log']);
        Log::forgetChannel('audit');

        User::factory()->create();

        $this->assertStringContainsString('user.created', file_get_contents(glob($dir.'/audit*.log')[0]));
        File::deleteDirectory($dir);
    }

    public function test_openapi_e_gerado_a_partir_das_rotas(): void
    {
        $out = 'storage/framework/testing/openapi-'.uniqid().'.yaml';
        Artisan::call('erp:openapi', ['--output' => $out]);
        $doc = Yaml::parseFile(base_path($out));
        File::delete(base_path($out));

        $this->assertSame('3.0.3', $doc['openapi']);
        $this->assertArrayHasKey('post', $doc['paths']['/auth/login']);
        $this->assertArrayNotHasKey('security', $doc['paths']['/auth/login']['post']);
        $this->assertArrayHasKey('security', $doc['paths']['/me']['get']);
        $this->assertSame('audit.view', $doc['paths']['/audit-logs']['get']['x-required-permission']);
        $this->assertArrayHasKey('/auth/sessions/{ref}', $doc['paths']);
        $this->assertArrayHasKey('429', $doc['paths']['/auth/login']['post']['responses']);
    }

    public function test_mensagens_de_validacao_em_portugues(): void
    {
        app()->setLocale('pt_BR');

        $res = $this->spa()->postJson('/api/v1/auth/login', [])->assertStatus(422);

        $this->assertSame('O campo e-mail é obrigatório.', $res->json('error.details.email.0'));
        $this->assertSame('O campo senha é obrigatório.', $res->json('error.details.password.0'));
    }

    public function test_senha_fraca_tem_mensagem_em_portugues(): void
    {
        app()->setLocale('pt_BR');
        $user = User::factory()->create();

        $res = $this->actingAs($user, 'sanctum')->putJson('/api/v1/me/password', [
            'current_password' => 'password', 'password' => 'fraca', 'password_confirmation' => 'fraca',
        ])->assertStatus(422);

        $this->assertStringContainsString('senha', implode(' ', $res->json('error.details.password')));
    }
}
