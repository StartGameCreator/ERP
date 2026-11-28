<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Modules\Identity\Notifications\ResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\Concerns\FoundationHelpers;
use Tests\TestCase;

class PasswordTest extends TestCase
{
    use FoundationHelpers, RefreshDatabase;

    public function test_esqueci_senha_resposta_generica_e_envia_para_existente(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'ana@example.com']);

        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'ana@example.com'])->assertOk();
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'ninguem@example.com'])->assertOk();

        Notification::assertSentTo($user, ResetPasswordNotification::class);
        Notification::assertCount(1);
    }

    public function test_redefinir_senha_com_token_valido(): void
    {
        $user = User::factory()->create(['email' => 'ana@example.com']);
        $token = Password::createToken($user);

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $token, 'email' => 'ana@example.com',
            'password' => 'NovaSenha123', 'password_confirmation' => 'NovaSenha123',
        ])->assertOk();

        $this->spa()->postJson('/api/v1/auth/login', ['email' => 'ana@example.com', 'password' => 'NovaSenha123'])->assertOk();
    }

    public function test_redefinir_com_token_invalido_falha(): void
    {
        User::factory()->create(['email' => 'ana@example.com']);

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => 'invalido', 'email' => 'ana@example.com',
            'password' => 'NovaSenha123', 'password_confirmation' => 'NovaSenha123',
        ])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_RESET_TOKEN');
    }

    public function test_alterar_senha_exige_senha_atual_e_regra_forte(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')->putJson('/api/v1/me/password', [
            'current_password' => 'errada', 'password' => 'NovaSenha123', 'password_confirmation' => 'NovaSenha123',
        ])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_CURRENT_PASSWORD');

        $this->actingAs($user, 'sanctum')->putJson('/api/v1/me/password', [
            'current_password' => 'password', 'password' => 'fraca', 'password_confirmation' => 'fraca',
        ])->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');

        $this->actingAs($user, 'sanctum')->putJson('/api/v1/me/password', [
            'current_password' => 'password', 'password' => 'NovaSenha123', 'password_confirmation' => 'NovaSenha123',
        ])->assertOk();
    }
}
