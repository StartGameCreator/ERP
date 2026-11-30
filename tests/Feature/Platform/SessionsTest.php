<?php

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Modules\Identity\Services\SessionRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Tests\Concerns\FoundationHelpers;
use Tests\TestCase;

class SessionsTest extends TestCase
{
    use FoundationHelpers, RefreshDatabase;

    private function handler()
    {
        return app('session')->driver()->getHandler();
    }

    /** Cria uma sessão "viva" no armazenamento e a registra para o usuário. */
    private function openSession(User $user, string $sid, string $ip = '10.0.0.1'): string
    {
        $this->handler()->write($sid, 'payload');
        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => 'TesteBrowser']);
        $session = app('session')->driver();
        $session->setId($sid);
        $request->setLaravelSession($session);
        app(SessionRegistry::class)->register($user, $request);

        return SessionRegistry::ref($sid);
    }

    public function test_lista_apenas_sessoes_vivas_sem_expor_o_id_real(): void
    {
        $user = User::factory()->create();
        $a = $this->openSession($user, str_repeat('a', 40));
        $this->openSession($user, str_repeat('b', 40));
        $this->handler()->destroy(str_repeat('b', 40)); // expirou

        $res = $this->actingAs($user, 'sanctum')->getJson('/api/v1/auth/sessions')->assertOk();

        $res->assertJsonCount(1, 'data')->assertJsonPath('data.0.ref', $a);
        $this->assertStringNotContainsString(str_repeat('a', 40), $res->getContent());
    }

    public function test_encerrar_uma_sessao_a_destroi(): void
    {
        $user = User::factory()->create();
        $ref = $this->openSession($user, str_repeat('c', 40));

        $this->actingAs($user, 'sanctum')->deleteJson("/api/v1/auth/sessions/{$ref}")->assertOk();

        $this->assertSame('', $this->handler()->read(str_repeat('c', 40)));
        $this->actingAs($user, 'sanctum')->getJson('/api/v1/auth/sessions')->assertJsonCount(0, 'data');
    }

    public function test_nao_encerra_sessao_de_outro_usuario(): void
    {
        $dono = User::factory()->create();
        $outro = User::factory()->create();
        $ref = $this->openSession($dono, str_repeat('d', 40));

        $this->actingAs($outro, 'sanctum')->deleteJson("/api/v1/auth/sessions/{$ref}")->assertStatus(404);

        $this->assertNotSame('', $this->handler()->read(str_repeat('d', 40)));
    }

    public function test_encerrar_as_outras_sessoes(): void
    {
        $user = User::factory()->create();
        $this->openSession($user, str_repeat('e', 40));
        $this->openSession($user, str_repeat('f', 40));

        $this->actingAs($user, 'sanctum')->deleteJson('/api/v1/auth/sessions')->assertOk()->assertJsonPath('data.revoked', 2);

        $this->assertSame('', $this->handler()->read(str_repeat('e', 40)));
        $this->assertSame('', $this->handler()->read(str_repeat('f', 40)));
    }

    public function test_redefinir_a_senha_encerra_todas_as_sessoes(): void
    {
        $user = User::factory()->create(['email' => 'ana@example.com']);
        $this->openSession($user, str_repeat('g', 40));
        $token = Password::createToken($user);

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $token, 'email' => 'ana@example.com',
            'password' => 'NovaSenha123', 'password_confirmation' => 'NovaSenha123',
        ])->assertOk();

        $this->assertSame('', $this->handler()->read(str_repeat('g', 40)));
    }

    public function test_ref_e_deterministica_e_nao_reversivel(): void
    {
        $this->assertSame(SessionRegistry::ref('x'), SessionRegistry::ref('x'));
        $this->assertNotSame(SessionRegistry::ref('x'), SessionRegistry::ref('y'));
        $this->assertSame(32, strlen(SessionRegistry::ref('x')));
    }
}
