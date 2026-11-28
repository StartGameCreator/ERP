<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\FoundationHelpers;
use Tests\TestCase;

class MfaTest extends TestCase
{
    use FoundationHelpers, RefreshDatabase;

    private function enableMfa(User $user): array
    {
        $secret = $this->actingAs($user, 'sanctum')->postJson('/api/v1/auth/mfa/setup')
            ->assertOk()->json('data.secret');
        $code = (new Google2FA())->getCurrentOtp($secret);
        $codes = $this->actingAs($user, 'sanctum')->postJson('/api/v1/auth/mfa/confirm', ['code' => $code])
            ->assertOk()->json('data.recovery_codes');

        return [$secret, $codes];
    }

    public function test_ativar_mfa_gera_codigos_de_recuperacao(): void
    {
        $user = User::factory()->create();
        [, $codes] = $this->enableMfa($user);

        $this->assertCount(8, $codes);
        $this->assertTrue($user->fresh()->hasMfa());
    }

    public function test_login_exige_codigo_quando_mfa_ativo(): void
    {
        $user = User::factory()->create(['email' => 'ana@example.com']);
        [$secret] = $this->enableMfa($user);

        $this->spa()->postJson('/api/v1/auth/login', ['email' => 'ana@example.com', 'password' => 'password'])
            ->assertStatus(401)->assertJsonPath('error.code', 'MFA_REQUIRED');

        $this->spa()->postJson('/api/v1/auth/login', ['email' => 'ana@example.com', 'password' => 'password', 'mfa_code' => '000000'])
            ->assertStatus(401)->assertJsonPath('error.code', 'INVALID_MFA_CODE');
    }

    public function test_codigo_totp_nao_pode_ser_reutilizado(): void
    {
        $user = User::factory()->create(['email' => 'ana@example.com']);
        [$secret] = $this->enableMfa($user);
        $code = (new Google2FA())->getCurrentOtp($secret);

        // O código usado na confirmação já foi consumido.
        $this->spa()->postJson('/api/v1/auth/login', ['email' => 'ana@example.com', 'password' => 'password', 'mfa_code' => $code])
            ->assertStatus(401)->assertJsonPath('error.code', 'INVALID_MFA_CODE');
    }

    public function test_codigo_de_recuperacao_vale_uma_vez(): void
    {
        $user = User::factory()->create(['email' => 'ana@example.com']);
        [, $codes] = $this->enableMfa($user);

        $this->spa()->postJson('/api/v1/auth/login', ['email' => 'ana@example.com', 'password' => 'password', 'mfa_code' => $codes[0]])
            ->assertOk();
        $this->spa()->postJson('/api/v1/auth/login', ['email' => 'ana@example.com', 'password' => 'password', 'mfa_code' => $codes[0]])
            ->assertStatus(401)->assertJsonPath('error.code', 'INVALID_MFA_CODE');
    }

    public function test_desativar_exige_senha_e_codigo(): void
    {
        $user = User::factory()->create();
        [, $codes] = $this->enableMfa($user);

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/auth/mfa/disable', ['password' => 'errada', 'code' => $codes[1]])
            ->assertStatus(422)->assertJsonPath('error.code', 'INVALID_CURRENT_PASSWORD');

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/auth/mfa/disable', ['password' => 'password', 'code' => $codes[1]])
            ->assertOk();
        $this->assertFalse($user->fresh()->hasMfa());
    }
}
