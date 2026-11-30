<?php

namespace Tests\Feature\Fiscal;

use App\Modules\Fiscal\Models\FiscalRule;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** API de naturezas de operação e regras: quem vê, quem grava, validação do resultado e isolamento. */
class RulesApiTest extends FiscalTestCase
{
    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'tax' => 'icms', 'name' => 'Redução cesta básica', 'ncm_prefix' => '1905', 'uf_origin' => 'GO',
            'result' => ['cst' => '20', 'rate' => 'auto', 'base_reduction_pct' => 30], 'valid_from' => '2026-01-01', 'legal_act' => 'RCTE-GO, Anexo IX',
        ];
    }

    public function test_empresa_ve_as_regras_da_plataforma_e_cria_a_sua(): void
    {
        $this->getJson('/api/v1/fiscal/rules?tax=icms')->assertOk()->assertJsonCount(18, 'data')->assertJsonPath('data.0.source', 'platform');

        $this->postJson('/api/v1/fiscal/rules', $this->payload())->assertCreated()
            ->assertJsonPath('data.source', 'company')
            ->assertJsonPath('data.result', ['cst' => '20', 'rate' => 'auto', 'base_reduction_pct' => '30'])
            ->assertJsonPath('data.validated', false);
        $this->assertDatabaseHas('fiscal_rules', ['name' => 'Redução cesta básica', 'tenant_id' => $this->tenant->id, 'scope' => null]);
    }

    public function test_empresa_nao_altera_regra_da_plataforma(): void
    {
        $platform = FiscalRule::withoutGlobalScopes()->where('seed_key', 'icms.GO.sale')->sole();

        $this->putJson("/api/v1/fiscal/rules/{$platform->id}", $this->payload())->assertForbidden()
            ->assertJsonPath('error.message', 'Este registro é da plataforma e vale para todas as empresas. Crie um registro da empresa para substituí-lo.');
        $this->deleteJson("/api/v1/fiscal/rules/{$platform->id}")->assertForbidden();
    }

    public function test_plataforma_mantem_as_regras_base_sem_regra_por_produto(): void
    {
        $this->actingAs($this->platformAdmin(), 'sanctum');

        $this->postJson('/api/v1/fiscal/rules', $this->payload(['product_id' => $this->pao->id]))->assertStatus(422)->assertJsonValidationErrors(['product_id'], 'error.details');
        $id = $this->postJson('/api/v1/fiscal/rules', $this->payload())->assertCreated()->assertJsonPath('data.source', 'platform')->json('data.id');
        $this->assertNull(FiscalRule::withoutGlobalScopes()->find($id)->tenant_id);
    }

    public function test_resultado_e_validado_por_tributo(): void
    {
        $this->postJson('/api/v1/fiscal/rules', $this->payload(['result' => ['rate' => 'auto']]))
            ->assertStatus(422)->assertJsonValidationErrors(['result.cst', 'result.csosn'], 'error.details');
        $this->postJson('/api/v1/fiscal/rules', $this->payload(['result' => ['cst' => '00', 'rate' => 'dezoito']]))
            ->assertStatus(422)->assertJsonValidationErrors(['result.rate' => 'Alíquota: informe um percentual entre 0 e 100 ou "auto" (tabela oficial).'], 'error.details');
        $this->postJson('/api/v1/fiscal/rules', $this->payload(['result' => ['cst' => '99', 'rate' => 'auto']]))
            ->assertStatus(422)->assertJsonValidationErrors(['result.cst'], 'error.details');
        $this->postJson('/api/v1/fiscal/rules', $this->payload(['tax' => 'pis_cofins', 'result' => ['cst' => '04', 'pis_rate' => 0, 'cofins_rate' => 0, 'aliquota_magica' => 1]]))
            ->assertStatus(422)->assertJsonValidationErrors(['result'], 'error.details');
        $this->postJson('/api/v1/fiscal/rules', $this->payload(['tax' => 'cfop', 'result' => ['code' => '5999']]))
            ->assertStatus(422)->assertJsonValidationErrors(['result.code'], 'error.details');
    }

    public function test_tributo_da_regra_nao_muda_na_edicao(): void
    {
        $id = $this->postJson('/api/v1/fiscal/rules', $this->payload())->json('data.id');

        $this->putJson("/api/v1/fiscal/rules/{$id}", $this->payload(['tax' => 'ipi', 'result' => ['cst' => '50', 'rate' => 5]]))
            ->assertStatus(422)->assertJsonValidationErrors(['tax'], 'error.details');
        $this->putJson("/api/v1/fiscal/rules/{$id}", $this->payload(['name' => 'Redução 2027', 'validated' => true]))->assertOk()->assertJsonPath('data.validated', true);
    }

    public function test_natureza_da_empresa_com_cfop_coerente_com_o_sentido(): void
    {
        $cfops = ['resale' => ['state' => '5102', 'interstate' => '6102']];

        $this->postJson('/api/v1/fiscal/operations', ['kind' => 'sale', 'name' => 'Venda balcão', 'direction' => 'out', 'purpose' => 1, 'is_revenue' => true, 'cfops' => ['resale' => ['state' => '1102', 'interstate' => '6102']]])
            ->assertStatus(422)->assertJsonValidationErrors(['cfops.resale.state' => 'CFOP 1102 não serve aqui: deve começar com 5.'], 'error.details');
        $this->postJson('/api/v1/fiscal/operations', ['kind' => 'sale', 'name' => 'Venda balcão', 'direction' => 'out', 'purpose' => 1, 'is_revenue' => true, 'cfops' => $cfops])
            ->assertCreated()->assertJsonPath('data.source', 'company');
        $this->postJson('/api/v1/fiscal/operations', ['kind' => 'sale', 'name' => 'venda BALCÃO', 'direction' => 'out', 'purpose' => 1, 'is_revenue' => true, 'cfops' => $cfops])
            ->assertStatus(422)->assertJsonValidationErrors(['name'], 'error.details');
        $this->getJson('/api/v1/fiscal/operations')->assertOk()->assertJsonCount(9, 'data.operations');
    }

    public function test_acesso_exige_o_modulo_fiscal_e_a_permissao(): void
    {
        $this->actingAs($this->tenantUser($this->tenant, ['fiscal.view']), 'sanctum');
        $this->getJson('/api/v1/fiscal/rules')->assertOk();
        $this->postJson('/api/v1/fiscal/rules', $this->payload())->assertForbidden();

        $this->tenant->forceFill(['modules' => ['estoque']])->save();
        $this->getJson('/api/v1/fiscal/rules')->assertForbidden();
    }

    public function test_revendedor_so_consulta(): void
    {
        $reseller = Reseller::query()->withoutGlobalScopes()->findOrFail($this->tenant->reseller_id);
        $reseller->forceFill(['modules' => ['fiscal']])->save();
        $this->actingAs($this->resellerUser($reseller, ['fiscal.view', 'fiscal.manage']), 'sanctum');

        $this->postJson('/api/v1/fiscal/rules', $this->payload())->assertForbidden();
    }

    public function test_empresa_nao_ve_nem_altera_regra_de_outra(): void
    {
        $other = Tenant::factory()->create(['modules' => ['fiscal']]);
        $foreign = FiscalRule::withoutGlobalScopes()->create(['tenant_id' => $other->id, 'tax' => 'icms', 'name' => 'Da outra', 'result' => ['cst' => '40', 'rate' => '0'], 'valid_from' => '2024-01-01']);

        $this->getJson('/api/v1/fiscal/rules?source=company')->assertOk()->assertJsonCount(0, 'data');
        $this->putJson("/api/v1/fiscal/rules/{$foreign->id}", $this->payload())->assertNotFound();

        // RLS: com papel restrito, a empresa lê as regras da plataforma, mas não grava regra compartilhada.
        $role = 'erp_rls_rule_'.Str::lower(Str::random(6));
        DB::statement("CREATE ROLE {$role} NOLOGIN NOSUPERUSER NOBYPASSRLS");
        DB::statement("GRANT SELECT, INSERT ON fiscal_rules, tenants TO {$role}");
        DB::statement("SET LOCAL ROLE {$role}");
        DB::select("select set_config('app.tenant_id', ?, true), set_config('app.reseller_id', ?, true), set_config('app.is_platform', 'off', true)", [$this->tenant->id, $this->tenant->reseller_id]);
        $this->assertSame(0, DB::table('fiscal_rules')->where('tenant_id', $other->id)->count());
        $this->assertGreaterThan(0, DB::table('fiscal_rules')->whereNull('tenant_id')->count());
        $this->expectExceptionMessage('row-level security');
        DB::table('fiscal_rules')->insert(['id' => (string) Str::uuid(), 'tax' => 'icms', 'name' => 'x', 'result' => '{}', 'valid_from' => '2024-01-01']);
    }
}
