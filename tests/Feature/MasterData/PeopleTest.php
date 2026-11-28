<?php

namespace Tests\Feature\MasterData;

use App\Models\User;
use App\Modules\MasterData\Models\Person;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\TenancyHelpers;
use Tests\TestCase;

class PeopleTest extends TestCase
{
    use RefreshDatabase, TenancyHelpers;

    private Tenant $tenant;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::factory()->create();
        $this->user = $this->tenantUser($this->tenant, ['people.view', 'people.manage']);
    }

    private function createPerson(array $overrides = []): TestResponse
    {
        return $this->actingAs($this->user, 'sanctum')->postJson('/api/v1/people', $overrides + [
            'kind' => 'company', 'name' => 'Padaria Sol LTDA', 'document' => '11.222.333/0001-81', 'roles' => ['customer', 'supplier'],
            'zip' => '01310-100', 'state' => 'sp',
        ]);
    }

    public function test_cadastra_empresa_com_documento_e_cep_normalizados(): void
    {
        $this->createPerson()->assertCreated()
            ->assertJsonPath('data.document', '11222333000181')
            ->assertJsonPath('data.zip', '01310100')
            ->assertJsonPath('data.state', 'SP')
            ->assertJsonPath('data.roles', ['customer', 'supplier']);

        $this->assertDatabaseHas('people', ['tenant_id' => $this->tenant->id, 'document' => '11222333000181']);
    }

    public function test_recusa_cnpj_com_digito_verificador_errado(): void
    {
        $this->createPerson(['document' => '11.222.333/0001-82'])->assertStatus(422)
            ->assertJsonValidationErrors(['document' => 'CNPJ inválido.'], 'error.details');
    }

    public function test_pessoa_fisica_exige_cpf_e_nao_cnpj(): void
    {
        $this->createPerson(['kind' => 'individual', 'name' => 'Ana', 'document' => '11222333000181'])->assertStatus(422)
            ->assertJsonValidationErrors(['document' => 'CPF inválido.'], 'error.details');
        $this->createPerson(['kind' => 'individual', 'name' => 'Ana', 'document' => '529.982.247-25'])->assertCreated();
    }

    public function test_documento_repetido_na_empresa_e_recusado_mas_vale_em_outra_empresa(): void
    {
        $this->createPerson()->assertCreated();
        $this->createPerson()->assertStatus(422)->assertJsonValidationErrors(['document'], 'error.details');

        $other = $this->tenantUser(Tenant::factory()->create(), ['people.manage']);
        $this->actingAs($other, 'sanctum')->postJson('/api/v1/people', ['kind' => 'company', 'name' => 'X', 'document' => '11222333000181', 'roles' => ['customer']])
            ->assertCreated();
    }

    public function test_exige_ao_menos_um_papel_valido(): void
    {
        $this->createPerson(['roles' => []])->assertStatus(422)->assertJsonValidationErrors(['roles'], 'error.details');
        $this->createPerson(['roles' => ['vendedor']])->assertStatus(422)->assertJsonValidationErrors(['roles.0'], 'error.details');
    }

    public function test_filtra_por_papel_e_pesquisa_pelo_documento(): void
    {
        Person::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Cliente Um', 'roles' => ['customer']]);
        Person::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Fornecedor Um', 'roles' => ['supplier'], 'document' => '52998224725']);
        $this->actingAs($this->user, 'sanctum');

        $this->getJson('/api/v1/people?role=supplier')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Fornecedor Um');
        $this->getJson('/api/v1/people?q=529.982')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_pessoa_de_outra_empresa_responde_404(): void
    {
        $foreign = Person::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $this->actingAs($this->user, 'sanctum');

        $this->getJson("/api/v1/people/{$foreign->id}")->assertStatus(404);
        $this->putJson("/api/v1/people/{$foreign->id}", ['name' => 'X', 'roles' => ['customer']])->assertStatus(404);
        $this->getJson('/api/v1/people')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_usuario_do_revendedor_nao_usa_cadastros_da_empresa(): void
    {
        $this->actingAs($this->resellerUser($this->tenant->reseller, ['people.view']), 'sanctum')
            ->getJson('/api/v1/people')->assertStatus(403)->assertJsonPath('error.code', 'TENANT_REQUIRED');
    }

    public function test_funcionario_ve_mas_nao_cadastra(): void
    {
        $employee = $this->tenantUser($this->tenant, ['people.view']);

        $this->actingAs($employee, 'sanctum')->getJson('/api/v1/people')->assertOk();
        $this->actingAs($employee, 'sanctum')->postJson('/api/v1/people', ['kind' => 'individual', 'name' => 'X', 'roles' => ['customer']])->assertStatus(403);
    }

    public function test_exclusao_e_logica_e_libera_o_documento(): void
    {
        $id = $this->createPerson()->json('data.id');

        $this->deleteJson("/api/v1/people/{$id}")->assertOk();

        $this->assertSoftDeleted('people', ['id' => $id]);
        $this->createPerson()->assertCreated();
    }
}
