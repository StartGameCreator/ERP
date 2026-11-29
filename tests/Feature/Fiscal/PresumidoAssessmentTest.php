<?php

namespace Tests\Feature\Fiscal;

use App\Modules\Finance\Models\Title;
use App\Modules\MasterData\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lucro Presumido: ICMS por filial (débitos × créditos × saldo credor), PIS/COFINS cumulativo e IRPJ/CSLL trimestral.
 * Venda padrão em GO: pão 2 kg (31,80) + bolo (30,00), ICMS 19% → 6,04 + 5,70 = 11,74;
 * PIS/COFINS sem o ICMS na base: (25,76 + 24,30) × 0,65% / 3% → PIS 0,17 + 0,16 = 0,33; COFINS 0,77 + 0,73 = 1,50.
 */
class PresumidoAssessmentTest extends FiscalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant->forceFill(['modules' => ['estoque', 'fiscal', 'financeiro']])->save();
        $this->user = $this->tenantUser($this->tenant, ['sales.view', 'sales.manage', 'stock.view', 'stock.manage', 'fiscal.view', 'fiscal.manage', 'finance.view']);
        $this->actingAs($this->user, 'sanctum');
        $this->regime('presumido');
        $this->putStock($this->pao, '50');
        $this->putStock($this->bolo, '50');
    }

    private function saleOn(string $date): void
    {
        $this->travelTo($date);
        $id = $this->postJson('/api/v1/sales-orders', ['type' => 'order', 'branch_id' => $this->branch->id, 'customer_id' => $this->contributorGo->id,
            'items' => [['product_id' => $this->pao->id, 'quantity' => '2'], ['product_id' => $this->bolo->id, 'quantity' => '1']]])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/sales-orders/{$id}/confirm")->assertOk();
        $this->postJson("/api/v1/sales-orders/{$id}/invoice")->assertOk();
    }

    /** Nota de entrada já recebida com crédito de ICMS (o fluxo completo está no InboundTest). */
    private function inboundCredit(string $receivedAt, int $icmsCents): void
    {
        $supplier = Person::factory()->create(['tenant_id' => $this->tenant->id, 'kind' => 'company', 'roles' => ['supplier']]);
        $doc = (string) Str::uuid();
        DB::table('inbound_documents')->insert(['id' => $doc, 'tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'access_key' => str_pad((string) random_int(1, PHP_INT_MAX), 44, '0', STR_PAD_LEFT),
            'model' => 55, 'series' => 1, 'number' => random_int(1, 99999), 'issued_at' => $receivedAt, 'supplier_id' => $supplier->id, 'supplier_document' => '11444777000161',
            'supplier_name' => 'Fornecedor', 'products_cents' => 10000, 'total_cents' => 10000, 'status' => 'received', 'received_at' => $receivedAt, 'xml' => '<x/>', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('inbound_document_items')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'inbound_document_id' => $doc, 'position' => 1, 'supplier_code' => 'X',
            'description' => 'X', 'cfop' => '5102', 'unit' => 'UN', 'quantity' => 1, 'gross_cents' => 10000, 'taxes' => '{}', 'credits' => json_encode(['icms' => $icmsCents]), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function item(string $period, string $kind): array
    {
        return collect($this->getJson("/api/v1/fiscal/assessments?period={$period}")->assertOk()->json('data.assessments'))
            ->first(fn ($a) => $a['kind'] === $kind && (($a['branch']['id'] ?? null) === ($kind === 'icms' ? $this->branch->id : null)));
    }

    public function test_icms_compensa_creditos_e_transporta_saldo_credor(): void
    {
        $this->travelTo('2026-11-28 10:00:00');
        $this->inboundCredit('2026-08-10 10:00:00', 20_00);   // agosto: só crédito → saldo credor de 20,00
        $this->postJson('/api/v1/fiscal/assessments/close', ['period' => '2026-08', 'kind' => 'icms', 'branch_id' => $this->branch->id])->assertCreated();
        $this->saleOn('2026-09-15 10:00:00');
        $this->inboundCredit('2026-09-20 10:00:00', 5_00);
        $this->travelTo('2026-11-28 10:00:00');

        $icms = $this->item('2026-09', 'icms');
        // 11,74 − 5,00 − 20,00 = −13,26 → nada a pagar e saldo credor de 13,26 para outubro.
        $this->assertSame([11_74, 5_00, 20_00, 0, 13_26], [$icms['details']['debits_cents'], $icms['details']['inbound_credits_cents'], $icms['details']['previous_balance_cents'],
            $icms['details']['own_due_cents'], $icms['details']['credit_balance_next_cents']]);
        $this->assertSame([], $icms['guides']);
        $this->assertSame('2026-10-12', $icms['due_date']); // dia 10 é sábado → segunda
    }

    public function test_icms_a_pagar_gera_guia_por_filial(): void
    {
        $this->saleOn('2026-10-05 10:00:00');
        $this->travelTo('2026-11-28 10:00:00');

        $this->postJson('/api/v1/fiscal/assessments/close', ['period' => '2026-10', 'kind' => 'icms', 'branch_id' => $this->branch->id])->assertCreated();

        $title = Title::withoutGlobalScopes()->where('description', 'ICMS próprio (GO) 10/2026 — Matriz')->sole();
        $this->assertSame([11_74, '2026-11-10', $this->branch->id], [$title->amount_cents, $title->due_date->toDateString(), $title->branch_id]);
        $this->assertNotNull($this->item('2026-10', 'icms')['closed']);
    }

    public function test_pis_cofins_cumulativo_com_darf_e_vencimento_antecipado(): void
    {
        $this->saleOn('2026-09-15 10:00:00');
        $this->travelTo('2026-11-28 10:00:00');

        $pc = $this->item('2026-09', 'pis_cofins');
        $this->assertSame([33, 1_50, 1_83], [$pc['details']['pis_cents'], $pc['details']['cofins_cents'], $pc['amount_cents']]);
        $this->assertSame(['DARF 8109', 'DARF 2172'], array_column($pc['guides'], 'code'));
        $this->assertSame('2026-10-23', $pc['due_date']); // dia 25 é domingo → antecipa para sexta

        $this->postJson('/api/v1/fiscal/assessments/close', ['period' => '2026-09', 'kind' => 'pis_cofins'])->assertCreated();
        $this->assertSame(2, Title::withoutGlobalScopes()->where('kind', 'payable')->where('description', 'like', '%09/2026%')->count());
    }

    public function test_irpj_csll_trimestral_com_outras_receitas_e_adicional(): void
    {
        $this->saleOn('2026-09-15 10:00:00');
        $this->travelTo('2026-11-28 10:00:00');
        $this->putJson('/api/v1/fiscal/assessments/inputs', ['months' => [['period' => '2026-09', 'external_revenue_cents' => 0, 'payroll_cents' => 0, 'other_revenue_cents' => 1_000_00]]])->assertOk();

        // Base IRPJ = 61,80 × 8% (4,94) + 1.000,00 = 1.004,94 → 15% = 150,74. CSLL = (61,80 × 12% = 7,42) + 1.000 = 1.007,42 × 9% = 90,67.
        $q3 = $this->item('2026-09', 'irpj_csll');
        $this->assertSame([100_494, 150_74, 0, 100_742, 90_67], [$q3['details']['irpj_base_cents'], $q3['details']['irpj_cents'], $q3['details']['irpj_additional_cents'],
            $q3['details']['csll_base_cents'], $q3['details']['csll_cents']]);
        $this->assertSame('2026-10-30', $q3['due_date']); // último dia útil de outubro
        $this->assertNull(collect($this->getJson('/api/v1/fiscal/assessments?period=2026-08')->json('data.assessments'))->firstWhere('kind', 'irpj_csll'));

        // Adicional de 10% sobre o que passa de R$ 60.000 no trimestre.
        $this->putJson('/api/v1/fiscal/assessments/inputs', ['months' => [['period' => '2026-09', 'external_revenue_cents' => 0, 'payroll_cents' => 0, 'other_revenue_cents' => 70_000_00]]])->assertOk();
        $this->assertSame(1_000_49, $this->item('2026-09', 'irpj_csll')['details']['irpj_additional_cents']);
    }

    public function test_presuncao_ajustada_pela_empresa_e_trimestre_fechado_trava_os_tres_meses(): void
    {
        $this->saleOn('2026-09-15 10:00:00');
        $this->travelTo('2026-11-28 10:00:00');
        $this->putJson('/api/v1/fiscal/settings', ['exclude_icms_from_pis_cofins' => true, 'presumption' => ['goods_irpj' => 1.6, 'goods_csll' => 12, 'services_irpj' => 32, 'services_csll' => 32]])
            ->assertOk()->assertJsonPath('data.presumption.goods_irpj', '1.60')->assertJsonPath('data.presumption_customized', true);

        $q3 = $this->item('2026-09', 'irpj_csll');
        $this->assertSame(99, $q3['details']['irpj_base_cents']); // 61,80 × 1,6%
        $this->assertContains('Percentuais de presunção ajustados pela empresa: conferir com o contador.', $q3['warnings']);

        $this->postJson('/api/v1/fiscal/assessments/close', ['period' => '2026-09', 'kind' => 'irpj_csll'])->assertCreated();
        $this->travelTo('2026-07-20 10:00:00');
        $draft = $this->postJson('/api/v1/sales-orders', ['type' => 'order', 'branch_id' => $this->branch->id, 'customer_id' => $this->contributorGo->id, 'items' => [['product_id' => $this->bolo->id, 'quantity' => '1']]])->json('data.id');
        $this->postJson("/api/v1/sales-orders/{$draft}/confirm")->assertOk();
        $this->postJson("/api/v1/sales-orders/{$draft}/invoice")->assertStatus(422)->assertJsonValidationErrors(['period'], 'error.details');
    }
}
