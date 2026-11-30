<?php

namespace Tests\Feature\Tenancy;

use App\Models\User;
use App\Modules\Tenants\Models\Brand;
use App\Modules\Tenants\Models\Domain;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\TenancyHelpers;
use Tests\TestCase;

/** Resolução do revendedor pelo domínio e regras de acesso por domínio. */
class DomainResolutionTest extends TestCase
{
    use RefreshDatabase, TenancyHelpers;

    private Reseller $reseller;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reseller = Reseller::factory()->create();
        $this->tenant = Tenant::factory()->for($this->reseller)->create();
        Domain::factory()->for($this->reseller)->create(['hostname' => 'erp.lojaazul.com.br']);
        Brand::factory()->for($this->reseller)->create(['display_name' => 'Loja Azul', 'colors' => ['accent' => '#0033AA']]);
    }

    public function test_marca_publica_vem_do_dominio_acessado(): void
    {
        $this->getJson('http://erp.lojaazul.com.br/api/v1/brand')
            ->assertOk()
            ->assertJsonPath('data.reseller_id', $this->reseller->id)
            ->assertJsonPath('data.display_name', 'Loja Azul')
            ->assertJsonPath('data.colors.accent', '#0033AA');
    }

    public function test_dominio_desconhecido_usa_a_marca_padrao_da_plataforma(): void
    {
        $this->getJson('http://outro.example.com/api/v1/brand')
            ->assertOk()
            ->assertJsonPath('data.reseller_id', null)
            ->assertJsonPath('data.display_name', config('app.name'));
    }

    public function test_dominio_nao_verificado_nao_identifica_o_revendedor(): void
    {
        Domain::factory()->unverified()->for($this->reseller)->create(['hostname' => 'novo.lojaazul.com.br']);

        $this->getJson('http://novo.lojaazul.com.br/api/v1/brand')->assertOk()->assertJsonPath('data.reseller_id', null);
    }

    public function test_dominio_de_revendedor_suspenso_nao_identifica_o_revendedor(): void
    {
        $this->reseller->update(['status' => 'suspended']);

        $this->getJson('http://erp.lojaazul.com.br/api/v1/brand')->assertOk()->assertJsonPath('data.reseller_id', null);
    }

    public function test_conta_de_outro_revendedor_nao_entra_por_este_dominio(): void
    {
        $outsider = User::factory()->forTenant(Tenant::factory()->create())->create(['password' => 'SenhaForte123']);

        $this->postJson('http://erp.lojaazul.com.br/api/v1/auth/token', [
            'email' => $outsider->email, 'password' => 'SenhaForte123', 'device_name' => 'Teste',
        ])->assertStatus(401)->assertJsonPath('error.code', 'INVALID_CREDENTIALS');
    }

    public function test_conta_do_revendedor_entra_pelo_dominio_dele(): void
    {
        $user = User::factory()->forTenant($this->tenant)->create(['password' => 'SenhaForte123']);

        $this->postJson('http://erp.lojaazul.com.br/api/v1/auth/token', [
            'email' => $user->email, 'password' => 'SenhaForte123', 'device_name' => 'Teste',
        ])->assertCreated();
    }

    public function test_sessao_de_outro_revendedor_neste_dominio_responde_403(): void
    {
        $outsider = User::factory()->forTenant(Tenant::factory()->create())->create();

        $this->actingAs($outsider, 'sanctum')->getJson('http://erp.lojaazul.com.br/api/v1/me')
            ->assertStatus(403)->assertJsonPath('error.code', 'DOMAIN_MISMATCH');
    }

    public function test_administrador_da_plataforma_entra_por_qualquer_dominio(): void
    {
        $this->actingAs($this->platformAdmin(), 'sanctum')->getJson('http://erp.lojaazul.com.br/api/v1/me')->assertOk();
    }

    public function test_empresa_suspensa_perde_o_acesso_com_403(): void
    {
        $user = User::factory()->forTenant($this->tenant)->create();
        $this->tenant->update(['status' => 'suspended']);

        $this->actingAs($user, 'sanctum')->getJson('/api/v1/me')
            ->assertStatus(403)->assertJsonPath('error.code', 'ACCOUNT_SUSPENDED');
    }

    public function test_revendedor_suspenso_derruba_o_acesso_das_suas_empresas(): void
    {
        $user = User::factory()->forTenant($this->tenant)->create();
        $this->reseller->update(['status' => 'suspended']);

        $this->actingAs($user, 'sanctum')->getJson('/api/v1/me')->assertStatus(403)->assertJsonPath('error.code', 'ACCOUNT_SUSPENDED');
    }

    public function test_usuario_de_empresa_herda_o_revendedor_da_empresa(): void
    {
        $user = User::factory()->create(['tenant_id' => $this->tenant->id, 'reseller_id' => null]);

        $this->assertSame($this->reseller->id, $user->reseller_id);
    }
}
