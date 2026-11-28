<?php

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Modules\Identity\Notifications\SecurityAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\FoundationHelpers;
use Tests\TestCase;

class SecurityNotificationsTest extends TestCase
{
    use FoundationHelpers, RefreshDatabase;

    public function test_alterar_senha_gera_alerta(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')->putJson('/api/v1/me/password', [
            'current_password' => 'password', 'password' => 'NovaSenha123', 'password_confirmation' => 'NovaSenha123',
        ])->assertOk();

        Notification::assertSentTo($user, SecurityAlert::class, fn ($n) => $n->event === 'auth.password_changed');
    }

    public function test_novo_dispositivo_gera_alerta(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'ana@example.com']);

        $this->postJson('/api/v1/auth/token', ['email' => 'ana@example.com', 'password' => 'password', 'device_name' => 'Celular'])
            ->assertStatus(201);

        Notification::assertSentTo($user, SecurityAlert::class, fn ($n) => $n->event === 'auth.token_issued');
    }

    public function test_ativar_e_desativar_mfa_geram_alertas(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $secret = $this->actingAs($user, 'sanctum')->postJson('/api/v1/auth/mfa/setup')->json('data.secret');
        $codes = $this->actingAs($user, 'sanctum')->postJson('/api/v1/auth/mfa/confirm', ['code' => (new Google2FA())->getCurrentOtp($secret)])
            ->assertOk()->json('data.recovery_codes');
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/auth/mfa/disable', ['password' => 'password', 'code' => $codes[0]])->assertOk();

        Notification::assertSentTo($user, SecurityAlert::class, fn ($n) => $n->event === 'auth.mfa_enabled');
        Notification::assertSentTo($user, SecurityAlert::class, fn ($n) => $n->event === 'auth.mfa_disabled');
    }

    public function test_alerta_aparece_na_area_de_notificacoes_e_pode_ser_lido(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user, 'sanctum')->putJson('/api/v1/me/password', [
            'current_password' => 'password', 'password' => 'NovaSenha123', 'password_confirmation' => 'NovaSenha123',
        ])->assertOk();

        $list = $this->actingAs($user, 'sanctum')->getJson('/api/v1/me/notifications')->assertOk();
        $list->assertJsonPath('meta.unread', 1)->assertJsonPath('data.0.data.title', 'Senha alterada');

        $id = $list->json('data.0.id');
        $this->actingAs($user, 'sanctum')->postJson("/api/v1/me/notifications/{$id}/read")->assertOk();
        $this->actingAs($user, 'sanctum')->getJson('/api/v1/me/notifications')->assertJsonPath('meta.unread', 0);
    }
}
