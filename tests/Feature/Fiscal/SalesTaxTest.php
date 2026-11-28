<?php

namespace Tests\Feature\Fiscal;

use App\Modules\Finance\Models\Title;
use App\Modules\Fiscal\Models\FiscalRule;
use App\Modules\Fiscal\Services\SalesTaxService;
use App\Modules\Trade\Models\SalesOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/** Tributos calculados nos pedidos de venda: rateio, total da nota, bloqueio por erro, congelamento e reflexos. */
class SalesTaxTest extends FiscalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant->forceFill(['modules' => ['estoque', 'fiscal', 'financeiro']])->save();
        $this->user = $this->tenantUser($this->tenant, ['sales.view', 'sales.manage', 'stock.view', 'stock.manage', 'fiscal.view', 'fiscal.manage', 'finance.view']);
        $this->actingAs($this->user, 'sanctum');
        $this->putStock($this->pao, '10');
        $this->putStock($this->bolo, '10');
    }

    private function order(string $customerId, array $extra = []): TestResponse
    {
        return $this->postJson('/api/v1/sales-orders', $extra + [
            'type' => 'order', 'branch_id' => $this->branch->id, 'customer_id' => $customerId,
            'items' => [['product_id' => $this->pao->id, 'quantity' => '2'], ['product_id' => $this->bolo->id, 'quantity' => '1']],
        ]);
    }

    private function stRule(): FiscalRule
    {
        return $this->companyRule('icms_st', ['name' => 'ST pães', 'ncm_prefix' => '1905', 'result' => ['mva_pct' => '40', 'adjust_mva' => false, 'internal_rate' => 'auto']]);
    }

    public function test_pedido_calcula_por_item_com_rateio_do_desconto_e_cfop(): void
    {
        $this->regime('real', ['irpj_period' => 'quarterly']);

        // Itens: pão 2 kg × 15,90 = 31,80 e bolo 30,00. Desconto do pedido 10,00 rateado: 5,14 + 4,85 → sobra 0,01 no maior.
        $response = $this->order($this->contributorGo->id, ['discount_cents' => 1000])->assertCreated()
            ->assertJsonPath('data.fiscal.status', 'ok')
            ->assertJsonPath('data.items.0.cfop', '5102')
            ->assertJsonPath('data.items.0.order_discount_cents', 515)
            ->assertJsonPath('data.items.1.order_discount_cents', 485)
            ->assertJsonPath('data.total_cents', 6180 - 1000);

        // ICMS interno GO 19% sobre 31,80 − 5,15 = 26,65 → 5,06; e sobre 30,00 − 4,85 = 25,15 → 4,78.
        $this->assertSame(506 + 478, $response->json('data.fiscal.totals.icms'));
        $this->assertSame(['tax' => 'icms', 'code' => '00', 'base_cents' => 2665, 'rate' => '19.0000', 'amount_cents' => 506], $response->json('data.items.0.taxes.0'));
        $this->assertContains('Valor líquido = R$ 31,80 − R$ 5,15 = R$ 26,65', $response->json('data.items.0.tax_steps'));
        $this->assertSame(12, DB::table('document_taxes')->where('document_id', $response->json('data.id'))->count()); // 6 tributos × 2 itens
    }

    public function test_st_soma_ao_total_e_vai_para_o_contas_a_receber_no_faturamento(): void
    {
        $this->regime('presumido');
        $this->stRule();

        // Pão: base ST 31,80 × 1,40 = 44,52 × 19% = 8,46 − ICMS próprio 6,04 = 2,42.
        $id = $this->order($this->contributorGo->id)->assertCreated()
            ->assertJsonPath('data.items.0.cfop', '5403')
            ->assertJsonPath('data.items.0.taxes_added_cents', 242)
            ->assertJsonPath('data.fiscal.taxes_added_cents', 242)
            ->assertJsonPath('data.total_cents', 6180 + 242)->json('data.id');
        $this->postJson("/api/v1/sales-orders/{$id}/confirm")->assertOk();
        $this->postJson("/api/v1/sales-orders/{$id}/invoice")->assertOk();

        $this->assertSame(6180 + 242, (int) Title::withoutGlobalScopes()->where('document_id', $id)->sum('amount_cents'));
        $this->assertNotNull(SalesOrder::withoutGlobalScopes()->find($id)->taxes_frozen_at);
    }

    public function test_faturado_fica_congelado_mesmo_se_a_regra_mudar(): void
    {
        $this->regime('presumido');
        $rule = $this->stRule();
        $id = $this->order($this->contributorGo->id)->json('data.id');
        $this->postJson("/api/v1/sales-orders/{$id}/confirm")->assertOk();
        $this->postJson("/api/v1/sales-orders/{$id}/invoice")->assertOk();

        $rule->update(['result' => ['mva_pct' => '90', 'internal_rate' => 'auto']]);
        app(SalesTaxService::class)->calculate(SalesOrder::withoutGlobalScopes()->find($id));

        $this->getJson("/api/v1/sales-orders/{$id}")->assertOk()->assertJsonPath('data.items.0.taxes_added_cents', 242)->assertJsonPath('data.total_cents', 6180 + 242);
    }

    public function test_rascunho_salva_com_erro_fiscal_mas_nao_confirma(): void
    {
        $id = $this->order($this->contributorGo->id)->assertCreated()
            ->assertJsonPath('data.fiscal.status', 'error')
            ->assertJsonPath('data.fiscal.messages.errors.0', 'Item 1 (Pão francês): Defina o regime tributário da empresa vigente em 28/11/2026.')
            ->assertJsonPath('data.total_cents', 6180)->json('data.id');

        $this->postJson("/api/v1/sales-orders/{$id}/confirm")
            ->assertStatus(422)->assertJsonValidationErrors(['fiscal' => 'A tributação está incompleta: Item 1 (Pão francês): Defina o regime tributário da empresa vigente em 28/11/2026.'], 'error.details');
        $this->assertSame('draft', SalesOrder::withoutGlobalScopes()->find($id)->status);
    }

    public function test_consumidor_final_no_df_calcula_difal_sem_somar_ao_total(): void
    {
        $this->regime('real', ['irpj_period' => 'quarterly']);

        // Interestadual GO → DF a não contribuinte: 12% e DIFAL de base única (20% − 12%).
        $response = $this->order($this->consumerDf->id)->assertCreated()
            ->assertJsonPath('data.items.0.cfop', '6108')
            ->assertJsonPath('data.fiscal.totals.difal', 254 + 240)
            ->assertJsonPath('data.total_cents', 6180);
        $this->assertSame(382 + 360, $response->json('data.fiscal.totals.icms'));
    }

    public function test_devolucao_restitui_tambem_a_st_paga(): void
    {
        $this->regime('presumido');
        $this->stRule();
        $id = $this->order($this->contributorGo->id)->json('data.id');
        $this->postJson("/api/v1/sales-orders/{$id}/confirm")->assertOk();
        $this->postJson("/api/v1/sales-orders/{$id}/invoice")->assertOk();

        // 1 kg de 2: (31,80 + 2,42) ÷ 2 = 17,11.
        $this->postJson("/api/v1/sales-orders/{$id}/returns", ['reason' => 'Avaria', 'items' => [['product_id' => $this->pao->id, 'quantity' => '1']]])
            ->assertCreated()->assertJsonPath('data.total_cents', 1711);
    }

    public function test_sem_modulo_fiscal_nada_e_calculado(): void
    {
        $this->tenant->forceFill(['modules' => ['estoque']])->save();

        $id = $this->order($this->contributorGo->id)->assertCreated()->assertJsonPath('data.fiscal.status', 'none')->assertJsonPath('data.total_cents', 6180)->json('data.id');
        $this->assertSame(0, DB::table('document_taxes')->where('document_id', $id)->count());
    }

    public function test_parametros_tema_69_e_credito_do_simples(): void
    {
        $this->getJson('/api/v1/fiscal/settings')->assertOk()->assertJsonPath('data.exclude_icms_from_pis_cofins', true);
        $this->putJson('/api/v1/fiscal/settings', ['exclude_icms_from_pis_cofins' => false])->assertOk()->assertJsonPath('data.exclude_icms_from_pis_cofins', false);
        $this->putJson('/api/v1/fiscal/simples-credit-rates', ['period' => '2026-11', 'rate' => 2.5])->assertOk();
        $this->putJson('/api/v1/fiscal/simples-credit-rates', ['period' => '2026-11', 'rate' => 2.75])->assertOk()
            ->assertJsonPath('data.simples_credit_rates', [['period' => '2026-11', 'rate' => '2.7500']]);
        $this->putJson('/api/v1/fiscal/simples-credit-rates', ['period' => '11/2026', 'rate' => 1])
            ->assertStatus(422)->assertJsonValidationErrors(['period' => 'Informe o mês no formato AAAA-MM.'], 'error.details');
    }

    public function test_simples_com_credito_ao_adquirente_usa_a_aliquota_do_mes(): void
    {
        $this->regime('simples', ['simples_annexes' => ['I']]);
        $this->companyRule('icms', ['name' => 'Venda com crédito do Simples', 'operation_kind' => 'sale', 'result' => ['csosn' => '101', 'rate' => 'auto']]);
        $this->putJson('/api/v1/fiscal/simples-credit-rates', ['period' => '2026-11', 'rate' => 2.5])->assertOk();

        $this->order($this->contributorGo->id)->assertCreated()
            ->assertJsonPath('data.fiscal.status', 'ok')
            ->assertJsonPath('data.fiscal.totals.icms_sn_credit', 80 + 75); // 2,5% de 31,80 e de 30,00
    }

    public function test_simulador_calcula_valores_quando_recebe_quantidade_e_preco(): void
    {
        $this->regime('real', ['irpj_period' => 'quarterly']);

        $this->simulate('sale', ['person_id' => $this->contributorGo->id, 'quantity' => '2', 'unit_price_cents' => 5000])->assertOk()
            ->assertJsonPath('data.calculation.gross_cents', 10000)
            ->assertJsonPath('data.calculation.rows.0.tax', 'icms')
            ->assertJsonPath('data.calculation.rows.0.amount_cents', 1900);
    }
}
