<?php

namespace Tests\Feature\Fiscal;

use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\TradeScenario;
use Tests\TestCase;

/** Campos fiscais de filial (estabelecimento emissor), produto e pessoa. */
class FiscalRegistrationFieldsTest extends TestCase
{
    use RefreshDatabase, TradeScenario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTrade(['branches.view', 'branches.manage', 'products.view', 'products.manage', 'people.view', 'people.manage']);
        $this->tenant->forceFill(['tax_id' => '11222333000181'])->save();
        DB::table('ibge_municipalities')->insert([['code' => '5201108', 'name' => 'Anápolis', 'uf' => 'GO'], ['code' => '5300108', 'name' => 'Brasília', 'uf' => 'DF']]);
        $this->actingAs($this->user, 'sanctum');
    }

    public function test_filial_recebe_dados_do_estabelecimento_e_avisa_ie_que_nao_confere(): void
    {
        $this->patchJson("/api/v1/branches/{$this->branch->id}", [
            'cnpj' => '11.222.333/0002-62', 'state_registration' => '10.987.654-8', 'uf' => 'go', 'city_ibge' => '5201108', 'municipal_registration' => '12345',
        ])->assertOk()
            ->assertJsonPath('data.cnpj', '11222333000262')
            ->assertJsonPath('data.state_registration', '109876548')
            ->assertJsonPath('data.uf', 'GO')
            ->assertJsonPath('data.fiscal_warnings', ['A inscrição estadual não confere com o dígito verificador de GO. Confira o número.']);

        $this->patchJson("/api/v1/branches/{$this->branch->id}", ['state_registration' => '109876547'])->assertOk()->assertJsonPath('data.fiscal_warnings', []);
    }

    public function test_cnpj_da_filial_precisa_da_raiz_da_empresa_e_nao_se_repete(): void
    {
        $this->patchJson("/api/v1/branches/{$this->branch->id}", ['cnpj' => '11444777000161'])
            ->assertStatus(422)->assertJsonValidationErrors(['cnpj' => 'O CNPJ da filial deve ter a mesma raiz (8 primeiros dígitos) do CNPJ da empresa.'], 'error.details');
        $this->patchJson("/api/v1/branches/{$this->branch->id}", ['cnpj' => '11222333000263'])
            ->assertStatus(422)->assertJsonValidationErrors(['cnpj' => 'CNPJ inválido.'], 'error.details');

        $this->patchJson("/api/v1/branches/{$this->branch->id}", ['cnpj' => '11222333000262'])->assertOk();
        $this->patchJson("/api/v1/branches/{$this->branch2->id}", ['cnpj' => '11222333000262'])
            ->assertStatus(422)->assertJsonValidationErrors(['cnpj' => 'Este CNPJ já está em outra filial.'], 'error.details');
    }

    public function test_municipio_precisa_existir_e_ser_da_uf_da_filial(): void
    {
        $this->patchJson("/api/v1/branches/{$this->branch->id}", ['uf' => 'GO', 'city_ibge' => '5300108'])
            ->assertStatus(422)->assertJsonValidationErrors(['city_ibge' => 'O município informado é de DF, não de GO.'], 'error.details');
        $this->patchJson("/api/v1/branches/{$this->branch->id}", ['uf' => 'GO', 'city_ibge' => '5299999'])
            ->assertStatus(422)->assertJsonValidationErrors(['city_ibge' => 'Município (código IBGE) não encontrado.'], 'error.details');
        // Só a UF muda: o município já gravado continua sendo conferido contra a UF nova.
        $this->patchJson("/api/v1/branches/{$this->branch->id}", ['uf' => 'DF', 'city_ibge' => '5300108'])->assertOk();
    }

    public function test_ncm_do_produto_e_conferido_na_tabela_oficial_vigente(): void
    {
        $this->travelTo('2026-11-28');
        DB::table('fiscal_ncms')->insert([
            ['code' => '19059090', 'level' => 8, 'description' => 'Outros', 'valid_from' => '2022-04-01', 'valid_until' => null],
            ['code' => '19059010', 'level' => 8, 'description' => 'Extinto', 'valid_from' => '2022-04-01', 'valid_until' => '2024-06-30'],
        ]);
        $payload = fn (string $ncm, string $code) => ['type' => 'product', 'code' => $code, 'name' => 'Pão', 'unit_id' => $this->pao->unit_id, 'price_cents' => 100, 'ncm' => $ncm];

        $this->postJson('/api/v1/products', $payload('19059010', 'P1'))
            ->assertStatus(422)->assertJsonValidationErrors(['ncm' => 'NCM não encontrado na tabela oficial vigente.'], 'error.details');
        $this->postJson('/api/v1/products', $payload('1905.90.90', 'P2') + ['ex_tipi' => '01', 'sped_item_type' => '00', 'class_trib' => '000001'])
            ->assertCreated()->assertJsonPath('data.ncm', '19059090')->assertJsonPath('data.sped_item_type', '00')->assertJsonPath('data.class_trib', '000001');
        $this->postJson('/api/v1/products', $payload('19059090', 'P3') + ['sped_item_type' => '11'])
            ->assertStatus(422)->assertJsonValidationErrors(['sped_item_type'], 'error.details');
    }

    public function test_pessoa_contribuinte_precisa_de_ie_e_isento_nao_pode_ter_ie_numerica(): void
    {
        $person = fn (array $data) => $this->postJson('/api/v1/people', $data + ['kind' => 'company', 'name' => 'Cliente', 'roles' => ['customer'], 'state' => 'DF']);

        $person(['ie_indicator' => 1])
            ->assertStatus(422)->assertJsonValidationErrors(['state_registration' => 'Contribuinte do ICMS precisa da inscrição estadual (numérica).'], 'error.details');
        $person(['ie_indicator' => 2, 'state_registration' => '0730000100109'])
            ->assertStatus(422)->assertJsonValidationErrors(['state_registration' => 'Para contribuinte isento, deixe a inscrição estadual vazia ou "ISENTO".'], 'error.details');
        $person(['ie_indicator' => 1, 'state_registration' => '07.300001.001-09', 'city_ibge' => '5300108', 'simples_optant' => true, 'final_consumer' => false])
            ->assertCreated()
            ->assertJsonPath('data.state_registration', '0730000100109')
            ->assertJsonPath('data.ie_indicator', 1)
            ->assertJsonPath('data.simples_optant', true)
            ->assertJsonPath('data.fiscal_warnings', []);
        $person(['ie_indicator' => 9, 'city_ibge' => '5201108', 'name' => 'Outro'])
            ->assertStatus(422)->assertJsonValidationErrors(['city_ibge' => 'O município informado é de GO, não de DF.'], 'error.details');
    }

    public function test_empresa_nao_altera_filial_de_outra(): void
    {
        $other = Branch::factory()->for(Tenant::factory()->create())->create();

        $this->patchJson("/api/v1/branches/{$other->id}", ['cnpj' => '11222333000262'])->assertNotFound();
    }
}
