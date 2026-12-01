<?php

namespace Tests\Feature\Foundation;

use App\Models\User;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FoundationHelpers;
use Tests\TestCase;

class ProtectedRoutesTest extends TestCase
{
    use FoundationHelpers, RefreshDatabase;

    public function test_rotas_protegidas_exigem_autenticacao(): void
    {
        foreach (['/api/v1/me', '/api/v1/audit-logs', '/api/v1/auth/devices', '/api/v1/me/notifications'] as $url) {
            $this->getJson($url)->assertStatus(401)->assertJsonPath('error.code', 'UNAUTHENTICATED');
        }
    }

    public function test_api_sem_login_responde_401_mesmo_sem_pedir_json(): void
    {
        // Clientes como curl e robôs não mandam "Accept: application/json"; antes isso virava erro 500.
        foreach (['/api/v1/audit-logs', '/api/v1/system/health'] as $url) {
            $this->get($url)->assertStatus(401)->assertJsonPath('error.code', 'UNAUTHENTICATED');
        }
    }

    public function test_health_e_publico_e_traz_request_id(): void
    {
        $this->getJson('/api/v1/health')->assertOk()
            ->assertJsonPath('data.status', 'ok')->assertHeader('X-Request-Id');
    }

    public function test_rota_inexistente_usa_envelope_404(): void
    {
        $this->getJson('/api/v1/nao-existe')->assertStatus(404)
            ->assertJsonPath('success', false)->assertJsonPath('error.code', 'NOT_FOUND');
    }

    public function test_permissao_necessaria_para_auditoria(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')->getJson('/api/v1/audit-logs')
            ->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');

        $this->grant($user, ['audit.view']);
        $this->actingAs($user, 'sanctum')->getJson('/api/v1/audit-logs')->assertOk();
    }

    public function test_auditoria_e_escopada_ao_tenant_do_usuario(): void
    {
        $reseller = Reseller::create(['name' => 'Rev', 'slug' => 'rev']);
        $a = Tenant::create(['reseller_id' => $reseller->id, 'legal_name' => 'A LTDA']);
        $b = Tenant::create(['reseller_id' => $reseller->id, 'legal_name' => 'B LTDA']);

        $userA = User::factory()->create(['reseller_id' => $reseller->id, 'tenant_id' => $a->id]);
        $this->grant($userA, ['audit.view']);

        $rows = $this->actingAs($userA, 'sanctum')->getJson('/api/v1/audit-logs')->assertOk()->json('data');
        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $this->assertSame($a->id, $row['tenant_id']);
        }

        $admin = User::factory()->platformAdmin()->create();
        $all = collect($this->actingAs($admin, 'sanctum')->getJson('/api/v1/audit-logs?per_page=100')->json('data'))
            ->pluck('tenant_id')->filter()->unique();
        $this->assertTrue($all->contains($a->id) && $all->contains($b->id));
    }

    public function test_perfil_e_preferencias_persistem(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')->patchJson('/api/v1/me/profile', [
            'name' => 'Ana Souza', 'phone' => '11999990000', 'preferences' => ['theme' => 'dark'],
        ])->assertOk()->assertJsonPath('data.user.profile.preferences.theme', 'dark');

        $this->assertSame('Ana Souza', $user->fresh()->name);
        $this->assertSame('dark', $user->fresh()->profile->preferences['theme']);

        $this->actingAs($user, 'sanctum')->patchJson('/api/v1/me/profile', ['preferences' => ['theme' => 'neon']])
            ->assertStatus(422);
    }
}
