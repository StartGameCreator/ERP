<?php

namespace Tests\Feature\Tenancy;

use App\Models\User;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\TenancyHelpers;
use Tests\TestCase;

class ResellerDashboardTest extends TestCase
{
    use RefreshDatabase, TenancyHelpers;

    private Reseller $reseller;

    private Tenant $busy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reseller = Reseller::factory()->create(['max_tenants' => 10]);
        $this->busy = Tenant::factory()->for($this->reseller)->create(['trade_name' => 'Padaria Cheia', 'max_users' => 2]);
        Tenant::factory()->for($this->reseller)->suspended()->create(['max_branches' => 5]);
        User::factory()->forTenant($this->busy)->create(['last_login_at' => now()->subHour()]);
        User::factory()->forTenant($this->busy)->create(['status' => 'invited']);
        Branch::factory()->for($this->busy)->create();

        // Outro revendedor: nada dele pode aparecer.
        $other = Tenant::factory()->create(['max_users' => 1]);
        User::factory()->forTenant($other)->create(['last_login_at' => now()]);
    }

    public function test_revendedor_ve_os_proprios_indicadores(): void
    {
        $this->actingAs($this->resellerUser($this->reseller, ['tenants.view']), 'sanctum')
            ->getJson('/api/v1/dashboard/reseller')
            ->assertOk()
            ->assertJsonPath('data.tenants', ['total' => 2, 'active' => 1, 'suspended' => 1, 'limit' => 10])
            ->assertJsonPath('data.users.invited', 1)
            ->assertJsonPath('data.users.total', 3)
            ->assertJsonPath('data.branches', 1)
            ->assertJsonCount(1, 'data.near_limit')
            ->assertJsonPath('data.near_limit.0.name', 'Padaria Cheia')
            ->assertJsonPath('data.near_limit.0.users', 2)
            ->assertJsonCount(1, 'data.recent_logins')
            ->assertJsonPath('data.recent_logins.0.tenant', 'Padaria Cheia');
    }

    public function test_usuario_de_empresa_nao_acessa_o_painel_do_revendedor(): void
    {
        $this->actingAs($this->tenantUser(Tenant::factory()->for($this->reseller)->create(), ['tenants.view']), 'sanctum')->getJson('/api/v1/dashboard/reseller')->assertStatus(403);
    }

    public function test_plataforma_ve_todos_ou_filtra_um_revendedor(): void
    {
        $this->actingAs($this->platformAdmin(), 'sanctum');

        $this->getJson('/api/v1/dashboard/reseller')->assertOk()->assertJsonPath('data.tenants.total', 3)->assertJsonPath('data.reseller', null);
        $this->getJson("/api/v1/dashboard/reseller?reseller_id={$this->reseller->id}")->assertOk()->assertJsonPath('data.tenants.total', 2);
    }

    public function test_suspende_varias_empresas_e_ignora_as_de_outro_revendedor(): void
    {
        $foreign = Tenant::factory()->create();
        $user = $this->resellerUser($this->reseller, ['tenants.manage']);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/tenants/bulk-status', ['ids' => [$this->busy->id, $foreign->id], 'status' => 'suspended'])
            ->assertOk()
            ->assertJsonPath('data.updated', 1);

        $this->assertSame('suspended', $this->busy->fresh()->status);
        $this->assertSame('active', $foreign->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['event' => 'tenant.updated', 'auditable_id' => $this->busy->id]);
    }

    public function test_usuario_de_empresa_nao_altera_status_em_lote(): void
    {
        $own = Tenant::factory()->for($this->reseller)->create();

        $this->actingAs($this->tenantUser($own, ['tenants.manage']), 'sanctum')
            ->postJson('/api/v1/tenants/bulk-status', ['ids' => [$own->id], 'status' => 'suspended'])
            ->assertStatus(403);
    }
}
