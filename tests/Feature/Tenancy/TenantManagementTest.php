<?php

namespace Tests\Feature\Tenancy;

use App\Models\User;
use App\Modules\Tenants\Exceptions\LimitReached;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\TenancyHelpers;
use Tests\TestCase;

/** Revendedores, empresas, filiais e limites contratados. */
class TenantManagementTest extends TestCase
{
    use RefreshDatabase, TenancyHelpers;

    private Reseller $reseller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reseller = Reseller::factory()->create();
    }

    public function test_plataforma_cria_revendedor_com_marca_inicial(): void
    {
        $id = $this->actingAs($this->platformAdmin(), 'sanctum')
            ->postJson('/api/v1/resellers', ['name' => 'Loja Azul', 'slug' => 'loja-azul', 'max_tenants' => 10])
            ->assertCreated()
            ->assertJsonPath('data.max_tenants', 10)
            ->json('data.id');

        $this->assertDatabaseHas('brands', ['reseller_id' => $id, 'display_name' => 'Loja Azul']);
    }

    public function test_revendedor_nao_altera_o_proprio_limite_mesmo_com_permissao(): void
    {
        $user = $this->resellerUser($this->reseller, ['resellers.manage']);

        $this->actingAs($user, 'sanctum')->patchJson("/api/v1/resellers/{$this->reseller->id}", ['max_tenants' => 9999])->assertStatus(403);
        $this->assertNull($this->reseller->fresh()->max_tenants);
    }

    public function test_revendedor_cria_empresa_no_proprio_revendedor(): void
    {
        $user = $this->resellerUser($this->reseller, ['tenants.manage']);

        $id = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/tenants', ['legal_name' => 'Padaria Sol LTDA', 'tax_id' => '12345678000199', 'reseller_id' => Reseller::factory()->create()->id])
            ->assertCreated()
            ->json('data.id');

        $this->assertDatabaseHas('tenants', ['id' => $id, 'reseller_id' => $this->reseller->id, 'status' => 'active', 'timezone' => 'America/Sao_Paulo']);
    }

    public function test_plataforma_precisa_informar_o_revendedor_da_empresa(): void
    {
        $this->actingAs($this->platformAdmin(), 'sanctum')
            ->postJson('/api/v1/tenants', ['legal_name' => 'Padaria Sol LTDA'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reseller_id' => 'O campo revendedor é obrigatório.'], 'error.details');
    }

    public function test_recusa_cnpj_com_formato_invalido(): void
    {
        $user = $this->resellerUser($this->reseller, ['tenants.manage']);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/tenants', ['legal_name' => 'Padaria Sol LTDA', 'tax_id' => '12.345.678/0001-99'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['tax_id' => 'O formato do campo CNPJ/CPF é inválido.'], 'error.details');
    }

    public function test_recusa_cnpj_repetido_no_mesmo_revendedor(): void
    {
        Tenant::factory()->for($this->reseller)->create(['tax_id' => '12345678000199']);
        $user = $this->resellerUser($this->reseller, ['tenants.manage']);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/tenants', ['legal_name' => 'Outra LTDA', 'tax_id' => '12345678000199'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['tax_id' => 'O valor informado em CNPJ/CPF já está em uso.'], 'error.details');
    }

    public function test_limite_de_empresas_do_revendedor_e_respeitado(): void
    {
        $this->reseller->update(['max_tenants' => 1]);
        Tenant::factory()->for($this->reseller)->create();
        $user = $this->resellerUser($this->reseller, ['tenants.manage']);

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/tenants', ['legal_name' => 'Excedente LTDA'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'LIMIT_REACHED')
            ->assertJsonPath('error.details.limit', 1);
        $this->assertDatabaseMissing('tenants', ['legal_name' => 'Excedente LTDA']);
    }

    public function test_usuario_de_empresa_nao_cria_empresa_mesmo_com_permissao(): void
    {
        $user = $this->tenantUser(Tenant::factory()->for($this->reseller)->create(), ['tenants.manage']);

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/tenants', ['legal_name' => 'Nova LTDA'])->assertStatus(403);
    }

    public function test_empresa_altera_os_proprios_dados_mas_nao_status_nem_limites(): void
    {
        $tenant = Tenant::factory()->for($this->reseller)->create(['max_users' => 3]);
        $user = $this->tenantUser($tenant, ['tenants.manage']);

        $this->actingAs($user, 'sanctum')
            ->patchJson("/api/v1/tenants/{$tenant->id}", ['trade_name' => 'Padaria do Sol', 'max_users' => 1000, 'status' => 'active', 'reseller_id' => Reseller::factory()->create()->id])
            ->assertOk()
            ->assertJsonPath('data.trade_name', 'Padaria do Sol')
            ->assertJsonPath('data.max_users', 3);

        $this->assertDatabaseHas('tenants', ['id' => $tenant->id, 'trade_name' => 'Padaria do Sol', 'max_users' => 3, 'reseller_id' => $this->reseller->id]);
    }

    public function test_revendedor_suspende_empresa_e_define_limites(): void
    {
        $tenant = Tenant::factory()->for($this->reseller)->create();
        $user = $this->resellerUser($this->reseller, ['tenants.manage']);

        $this->actingAs($user, 'sanctum')
            ->patchJson("/api/v1/tenants/{$tenant->id}", ['status' => 'suspended', 'max_users' => 5, 'max_branches' => 2])
            ->assertOk();

        $this->assertDatabaseHas('tenants', ['id' => $tenant->id, 'status' => 'suspended', 'max_users' => 5, 'max_branches' => 2]);
    }

    public function test_limite_de_filiais_da_empresa_e_respeitado(): void
    {
        $tenant = Tenant::factory()->for($this->reseller)->create(['max_branches' => 1]);
        Branch::factory()->for($tenant)->create();
        $user = $this->tenantUser($tenant, ['branches.manage']);

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/branches', ['name' => 'Segunda', 'code' => 'F02'])
            ->assertStatus(422)->assertJsonPath('error.code', 'LIMIT_REACHED');
    }

    public function test_limite_de_usuarios_da_empresa_impede_novo_usuario(): void
    {
        $tenant = Tenant::factory()->for($this->reseller)->create(['max_users' => 1]);
        User::factory()->forTenant($tenant)->create();

        $this->expectException(LimitReached::class);

        User::factory()->forTenant($tenant)->create();
    }

    public function test_nova_matriz_desmarca_a_anterior(): void
    {
        $tenant = Tenant::factory()->for($this->reseller)->create();
        $old = Branch::factory()->for($tenant)->create(['is_headquarters' => true]);
        $user = $this->tenantUser($tenant, ['branches.manage']);

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/branches', ['name' => 'Nova sede', 'code' => 'SEDE', 'is_headquarters' => true])
            ->assertCreated()->assertJsonPath('data.is_headquarters', true);

        $this->assertFalse($old->fresh()->is_headquarters);
    }

    public function test_codigo_de_filial_repetido_na_mesma_empresa_e_recusado(): void
    {
        $tenant = Tenant::factory()->for($this->reseller)->create();
        Branch::factory()->for($tenant)->create(['code' => 'F01']);
        $user = $this->tenantUser($tenant, ['branches.manage']);

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/branches', ['name' => 'Outra', 'code' => 'F01'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code' => 'O valor informado em código já está em uso.'], 'error.details');
    }

    public function test_alteracoes_de_empresa_entram_na_auditoria_do_revendedor(): void
    {
        $tenant = Tenant::factory()->for($this->reseller)->create();
        $user = $this->resellerUser($this->reseller, ['tenants.manage']);

        $this->actingAs($user, 'sanctum')->patchJson("/api/v1/tenants/{$tenant->id}", ['trade_name' => 'Auditada'])->assertOk();

        $this->assertDatabaseHas('audit_logs', ['event' => 'tenant.updated', 'auditable_id' => $tenant->id, 'user_id' => $user->id]);
    }
}
