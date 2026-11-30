<?php

namespace Tests\Feature\Tenancy;

use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\TenancyHelpers;
use Tests\TestCase;

/**
 * Critério da Fase 3: dois revendedores, empresas totalmente isoladas.
 * Registro de outra empresa responde 404 (não confirma que existe).
 */
class TenantIsolationTest extends TestCase
{
    use RefreshDatabase, TenancyHelpers;

    private Reseller $resellerA;

    private Reseller $resellerB;

    private Tenant $tenantA1;

    private Tenant $tenantA2;

    private Tenant $tenantB;

    private Branch $branchA1;

    private Branch $branchA2;

    private Branch $branchB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resellerA = Reseller::factory()->create();
        $this->resellerB = Reseller::factory()->create();
        $this->tenantA1 = Tenant::factory()->for($this->resellerA)->create();
        $this->tenantA2 = Tenant::factory()->for($this->resellerA)->create();
        $this->tenantB = Tenant::factory()->for($this->resellerB)->create();
        $this->branchA1 = Branch::factory()->for($this->tenantA1)->create();
        $this->branchA2 = Branch::factory()->for($this->tenantA2)->create();
        $this->branchB = Branch::factory()->for($this->tenantB)->create();
    }

    public function test_usuario_de_empresa_lista_somente_as_proprias_filiais(): void
    {
        $user = $this->tenantUser($this->tenantA1, ['branches.view']);

        $this->actingAs($user, 'sanctum')->getJson('/api/v1/branches')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->branchA1->id);
    }

    public function test_filial_de_outra_empresa_responde_404_ao_ler_alterar_e_excluir(): void
    {
        $user = $this->tenantUser($this->tenantA1, ['branches.view', 'branches.manage']);
        $this->actingAs($user, 'sanctum');

        $this->getJson("/api/v1/branches/{$this->branchA2->id}")->assertStatus(404)->assertJsonPath('error.code', 'NOT_FOUND');
        $this->patchJson("/api/v1/branches/{$this->branchB->id}", ['name' => 'Invadida'])->assertStatus(404);
        $this->deleteJson("/api/v1/branches/{$this->branchB->id}")->assertStatus(404);

        $this->assertDatabaseHas('branches', ['id' => $this->branchB->id, 'name' => $this->branchB->name, 'deleted_at' => null]);
    }

    public function test_usuario_de_empresa_nao_cria_filial_em_outra_empresa(): void
    {
        $user = $this->tenantUser($this->tenantA1, ['branches.manage']);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/branches', ['tenant_id' => $this->tenantB->id, 'name' => 'X', 'code' => 'X1'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['tenant_id' => 'O campo empresa não é permitido.'], 'error.details');

        $this->assertDatabaseMissing('branches', ['code' => 'X1']);
    }

    public function test_revendedor_ve_as_filiais_de_todas_as_suas_empresas_e_nenhuma_de_outro(): void
    {
        $user = $this->resellerUser($this->resellerA, ['branches.view']);

        $ids = collect($this->actingAs($user, 'sanctum')->getJson('/api/v1/branches')->assertOk()->json('data'))->pluck('id');

        $this->assertEqualsCanonicalizing([$this->branchA1->id, $this->branchA2->id], $ids->all());
    }

    public function test_revendedor_nao_cria_filial_em_empresa_de_outro_revendedor(): void
    {
        $user = $this->resellerUser($this->resellerA, ['branches.manage']);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/branches', ['tenant_id' => $this->tenantB->id, 'name' => 'X', 'code' => 'X1'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['tenant_id' => 'Empresa não encontrada.'], 'error.details');
    }

    public function test_empresas_listadas_respeitam_o_revendedor_e_a_propria_empresa(): void
    {
        $reseller = $this->resellerUser($this->resellerA, ['tenants.view']);
        $ids = collect($this->actingAs($reseller, 'sanctum')->getJson('/api/v1/tenants')->assertOk()->json('data'))->pluck('id');
        $this->assertEqualsCanonicalizing([$this->tenantA1->id, $this->tenantA2->id], $ids->all());

        $tenantUser = $this->tenantUser($this->tenantA1, ['tenants.view']);
        $this->actingAs($tenantUser, 'sanctum')->getJson('/api/v1/tenants')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->tenantA1->id);
        $this->getJson("/api/v1/tenants/{$this->tenantA2->id}")->assertStatus(404);
    }

    public function test_revendedor_nao_enxerga_empresa_nem_revendedor_de_outro(): void
    {
        $user = $this->resellerUser($this->resellerA, ['tenants.view', 'resellers.view']);
        $this->actingAs($user, 'sanctum');

        $this->getJson("/api/v1/tenants/{$this->tenantB->id}")->assertStatus(404);
        $this->getJson("/api/v1/resellers/{$this->resellerB->id}")->assertStatus(404);
        $this->getJson('/api/v1/resellers')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->resellerA->id);
    }

    public function test_administrador_da_plataforma_ve_tudo(): void
    {
        $this->actingAs($this->platformAdmin(), 'sanctum');

        $this->getJson('/api/v1/branches')->assertOk()->assertJsonPath('meta.pagination.total', 3);
        $this->getJson('/api/v1/tenants')->assertOk()->assertJsonPath('meta.pagination.total', 3);
        $this->getJson("/api/v1/branches/{$this->branchB->id}")->assertOk();
    }

    public function test_filial_criada_por_usuario_de_empresa_fica_na_empresa_dele(): void
    {
        $user = $this->tenantUser($this->tenantA1, ['branches.manage']);

        $id = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/branches', ['name' => 'Centro', 'code' => 'C01'])
            ->assertCreated()
            ->json('data.id');

        $this->assertDatabaseHas('branches', ['id' => $id, 'tenant_id' => $this->tenantA1->id]);
    }

    public function test_sem_permissao_de_filiais_responde_403(): void
    {
        $user = $this->tenantUser($this->tenantA1);

        $this->actingAs($user, 'sanctum')->getJson('/api/v1/branches')->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');
    }

    public function test_rotas_de_multiempresa_exigem_autenticacao(): void
    {
        foreach (['/api/v1/branches', '/api/v1/tenants', '/api/v1/resellers'] as $url) {
            $this->getJson($url)->assertStatus(401)->assertJsonPath('error.code', 'UNAUTHENTICATED');
        }
    }
}
