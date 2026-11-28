<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_link_assinado_verifica_e_redireciona_para_o_frontend(): void
    {
        $user = User::factory()->unverified()->create();
        $url = URL::temporarySignedRoute('verification.verify', now()->addHour(), [
            'id' => $user->id, 'hash' => sha1($user->email),
        ]);

        $this->get($url)->assertRedirect(rtrim(config('erp.frontend_url'), '/').'/email-verified');
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    public function test_hash_incorreto_e_negado(): void
    {
        $user = User::factory()->unverified()->create();
        $url = URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $user->id, 'hash' => 'errado']);

        $this->getJson($url)->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_link_sem_assinatura_e_negado(): void
    {
        $user = User::factory()->unverified()->create();

        $this->getJson("/api/v1/auth/email/verify/{$user->id}/".sha1($user->email))->assertStatus(403);
    }
}
