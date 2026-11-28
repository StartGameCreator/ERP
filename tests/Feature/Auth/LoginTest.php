<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FoundationHelpers;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use FoundationHelpers, RefreshDatabase;

    public function test_login_com_sessao_funciona_e_audita(): void
    {
        $user = User::factory()->create(['email' => 'ana@example.com']);

        $res = $this->spa()->postJson('/api/v1/auth/login', ['email' => 'ANA@example.com', 'password' => 'password']);

        $res->assertOk()->assertJsonPath('success', true)->assertJsonPath('data.user.email', 'ana@example.com');
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertTrue(AuditLog::where('event', 'auth.login')->where('user_id', $user->id)->exists());
    }

    public function test_credenciais_invalidas_retornam_envelope_de_erro(): void
    {
        User::factory()->create(['email' => 'ana@example.com']);

        $this->spa()->postJson('/api/v1/auth/login', ['email' => 'ana@example.com', 'password' => 'errada'])
            ->assertStatus(401)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'INVALID_CREDENTIALS');

        $this->assertTrue(AuditLog::where('event', 'auth.login_failed')->exists());
    }

    public function test_bloqueia_apos_tentativas_excessivas(): void
    {
        User::factory()->create(['email' => 'ana@example.com']);

        for ($i = 0; $i < 5; $i++) {
            $this->spa()->postJson('/api/v1/auth/login', ['email' => 'ana@example.com', 'password' => 'x'])->assertStatus(401);
        }

        $this->spa()->postJson('/api/v1/auth/login', ['email' => 'ana@example.com', 'password' => 'password'])
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'TOO_MANY_ATTEMPTS');
    }

    public function test_usuario_inativo_nao_entra(): void
    {
        User::factory()->create(['email' => 'ana@example.com', 'status' => 'suspended']);

        $this->spa()->postJson('/api/v1/auth/login', ['email' => 'ana@example.com', 'password' => 'password'])
            ->assertStatus(401)->assertJsonPath('error.code', 'INVALID_CREDENTIALS');
    }

    public function test_login_por_sessao_exige_origem_spa(): void
    {
        User::factory()->create(['email' => 'ana@example.com']);

        $this->postJson('/api/v1/auth/login', ['email' => 'ana@example.com', 'password' => 'password'])
            ->assertStatus(400)->assertJsonPath('error.code', 'STATEFUL_REQUIRED');
    }

    public function test_validacao_retorna_422_com_detalhes(): void
    {
        $this->spa()->postJson('/api/v1/auth/login', ['email' => 'nao-e-email'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['details' => ['email', 'password']]]);
    }

    public function test_token_para_aplicativo_e_dispositivos(): void
    {
        User::factory()->create(['email' => 'ana@example.com']);

        $res = $this->postJson('/api/v1/auth/token', [
            'email' => 'ana@example.com', 'password' => 'password', 'device_name' => 'Celular da Ana',
        ])->assertStatus(201);

        $token = $res->json('data.token');
        $this->assertNotEmpty($token);

        $this->withToken($token)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.user.email', 'ana@example.com');
        $this->withToken($token)->getJson('/api/v1/auth/devices')
            ->assertOk()->assertJsonPath('data.0.name', 'Celular da Ana')->assertJsonPath('data.0.current', true);
    }
}
