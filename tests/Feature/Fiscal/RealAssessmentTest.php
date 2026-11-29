<?php

namespace Tests\Feature\Fiscal;

use App\Modules\MasterData\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lucro Real: PIS/COFINS não cumulativo, CIAP no ICMS, IPI, IRPJ/CSLL trimestral pelo LALUR/LACS (com compensação de
 * 30% e parte B) e estimativa mensal (receita e balancete de suspensão). Venda padrão em GO: pão 31,80 + bolo 30,00;
 * ICMS 6,04 + 5,70; PIS/COFINS sem o ICMS na base: PIS 0,43 + 0,40 = 0,83; COFINS 1,96 + 1,85 = 3,81.
 */
class RealAssessmentTest extends FiscalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant->forceFill(['modules' => ['estoque', 'fiscal', 'financeiro']])->save();
        $this->user = $this->tenantUser($this->tenant, ['sales.view', 'sales.manage', 'stock.view', 'stock.manage', 'fiscal.view', 'fiscal.manage', 'finance.view']);
        $this->actingAs($this->user, 'sanctum');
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
        $this->travelTo('2026-11-28 10:00:00');
    }

    /** Nota de entrada recebida com os créditos informados (o cálculo dos créditos está no InboundTest). */
    private function entry(string $receivedAt, array $credits): void
    {
        $supplier = Person::factory()->create(['tenant_id' => $this->tenant->id, 'kind' => 'company', 'roles' => ['supplier']]);
        $doc = (string) Str::uuid();
        DB::table('inbound_documents')->insert(['id' => $doc, 'tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'access_key' => str_pad((string) random_int(1, PHP_INT_MAX), 44, '0', STR_PAD_LEFT),
            'model' => 55, 'series' => 1, 'number' => random_int(1, 99999), 'issued_at' => $receivedAt, 'supplier_id' => $supplier->id, 'supplier_document' => '11444777000161',
            'supplier_name' => 'Fornecedor', 'products_cents' => 10000, 'total_cents' => 10000, 'status' => 'received', 'received_at' => $receivedAt, 'xml' => '<x/>', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('inbound_document_items')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'inbound_document_id' => $doc, 'position' => 1, 'supplier_code' => 'X',
            'description' => 'X', 'cfop' => '5102', 'unit' => 'UN', 'quantity' => 1, 'gross_cents' => 10000, 'taxes' => '{}', 'credits' => json_encode($credits), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function lalur(string $period, string $kind, string $appliesTo, int $cents): void
    {
        $this->postJson('/api/v1/fiscal/assessments/lalur', ['period' => $period, 'kind' => $kind, 'applies_to' => $appliesTo, 'description' => $kind, 'amount_cents' => $cents])->assertCreated();
    }

    private function item(string $period, string $kind, bool $branch = false): ?array
    {
        return collect($this->getJson("/api/v1/fiscal/assessments?period={$period}")->assertOk()->json('data.assessments'))
            ->first(fn ($a) => $a['kind'] === $kind && (! $branch || ($a['branch']['id'] ?? null) === $this->branch->id));
    }

    public function test_pis_cofins_nao_cumulativo_com_creditos_e_saldo_transportado(): void
    {
        $this->regime('real', ['irpj_period' => 'quarterly']);
        $this->entry('2026-08-10 10:00:00', ['pis' => 1_00, 'cofins' => 5_00]);
        $aug = $this->item('2026-08', 'pis_cofins');
        $this->assertSame([0, 1_00, 5_00], [$aug['amount_cents'], $aug['details']['credit_balance_next']['pis'], $aug['details']['credit_balance_next']['cofins']]);
        $this->postJson('/api/v1/fiscal/assessments/close', ['period' => '2026-08', 'kind' => 'pis_cofins'])->assertCreated();

        $this->saleOn('2026-09-15 10:00:00');
        $this->entry('2026-09-20 10:00:00', ['pis' => 10, 'cofins' => 50]);
        $sep = $this->item('2026-09', 'pis_cofins');
        // PIS: 0,83 − 0,10 − 1,00 → saldo 0,27; COFINS: 3,81 − 0,50 − 5,00 → saldo 1,69. Nada a pagar.
        $this->assertSame([83, 10, 1_00, 0, 27], [$sep['details']['pis']['debits_cents'], $sep['details']['pis']['usable_credits_cents'], $sep['details']['pis']['previous_balance_cents'],
            $sep['details']['pis']['due_cents'], $sep['details']['pis']['credit_balance_next_cents']]);
        $this->assertSame([3_81, 1_69], [$sep['details']['cofins']['debits_cents'], $sep['details']['cofins']['credit_balance_next_cents']]);

        $this->postJson('/api/v1/fiscal/assessments/close', ['period' => '2026-09', 'kind' => 'pis_cofins'])->assertCreated();
        $this->saleOn('2026-10-05 10:00:00');
        $oct = $this->item('2026-10', 'pis_cofins');
        $this->assertSame([83 - 27, 3_81 - 1_69], [$oct['details']['pis']['due_cents'], $oct['details']['cofins']['due_cents']]);
        $this->assertSame(['DARF 6912', 'DARF 5856'], array_column($oct['guides'], 'code'));
    }

    public function test_ciap_credita_1_48_avos_pelo_coeficiente_de_saidas_tributadas(): void
    {
        $this->regime('real', ['irpj_period' => 'quarterly']);
        $this->entry('2026-08-05 10:00:00', ['icms_ciap' => 48_00]); // ICMS de R$ 48,00 de um bem do ativo
        $this->saleOn('2026-09-15 10:00:00');

        $icms = $this->item('2026-09', 'icms', true);
        $this->assertSame([1, 1_00, '1.000000', 1_00], [$icms['details']['ciap']['assets'], $icms['details']['ciap']['installments_cents'], $icms['details']['ciap']['coefficient'], $icms['details']['ciap_credits_cents']]);
        $this->assertSame(11_74 - 1_00, $icms['details']['own_due_cents']);

        $oct = $this->item('2026-10', 'icms', true); // sem saídas: coeficiente zero
        $this->assertSame(0, $oct['details']['ciap_credits_cents']);
        $this->assertContains('Há parcelas do CIAP, mas nenhuma saída no mês: coeficiente zero, sem crédito do ativo neste mês.', $oct['warnings']);
    }

    public function test_ipi_aparece_so_com_movimento_e_transporta_saldo(): void
    {
        $this->regime('real', ['irpj_period' => 'quarterly']);
        $this->assertNull($this->item('2026-09', 'ipi'));
        $this->entry('2026-09-10 10:00:00', ['ipi' => 5_00]);

        $ipi = $this->item('2026-09', 'ipi', true);
        $this->assertSame([0, 5_00, 5_00], [$ipi['amount_cents'], $ipi['details']['credits_cents'], $ipi['details']['credit_balance_next_cents']]);
    }

    public function test_irpj_csll_trimestral_pelo_lalur_com_compensacao_de_30_por_cento(): void
    {
        $this->regime('real', ['irpj_period' => 'quarterly']);
        $this->lalur('2026-01', 'part_b_opening', 'irpj', 50_000_00);    // prejuízo fiscal de anos anteriores
        $this->lalur('2026-01', 'part_b_opening', 'csll', 30_000_00);    // base negativa
        $this->assertSame(['Informe o lucro contábil do trimestre (antes do IR/CSLL) no LALUR/LACS.'], $this->item('2026-09', 'irpj_csll')['errors']);

        $this->lalur('2026-09', 'accounting_profit', 'both', 100_000_00);
        $this->lalur('2026-08', 'addition', 'irpj', 20_000_00);          // ex.: multa indedutível
        $this->lalur('2026-07', 'exclusion', 'both', 5_000_00);          // ex.: equivalência patrimonial

        // IRPJ: 115.000 − compensação min(50.000; 30% = 34.500) = 80.500 → 15% = 12.075 + adicional 10% × 20.500 = 2.050.
        // CSLL: 95.000 − min(30.000; 28.500) = 66.500 → 9% = 5.985.
        $q3 = $this->item('2026-09', 'irpj_csll');
        $this->assertSame([34_500_00, 80_500_00, 12_075_00, 2_050_00], [$q3['details']['irpj_result']['compensated_cents'], $q3['details']['irpj_result']['taxable_cents'], $q3['details']['irpj_cents'], $q3['details']['irpj_additional_cents']]);
        $this->assertSame([28_500_00, 5_985_00], [$q3['details']['csll_result']['compensated_cents'], $q3['details']['csll_cents']]);
        $this->assertSame(['irpj' => 15_500_00, 'csll' => 1_500_00], $q3['details']['part_b_next']);
        $this->assertSame(['DARF 0220', 'DARF 6012'], array_column($q3['guides'], 'code'));

        $this->postJson('/api/v1/fiscal/assessments/close', ['period' => '2026-09', 'kind' => 'irpj_csll'])->assertCreated();
        $this->lalur('2026-12', 'accounting_profit', 'both', -10_000_00); // prejuízo no 4º trimestre aumenta a parte B
        $this->travelTo('2027-01-15 10:00:00');
        $q4 = $this->item('2026-12', 'irpj_csll');
        $this->assertSame(['irpj' => 15_500_00, 'csll' => 1_500_00], $q4['details']['part_b_before']);
        $this->assertSame(['irpj' => 25_500_00, 'csll' => 11_500_00], $q4['details']['part_b_next']);
        $this->assertSame(0, $q4['amount_cents']);
    }

    public function test_estimativa_mensal_pela_receita_bruta(): void
    {
        $this->regime('real', ['irpj_period' => 'annual_estimate', 'estimate_method' => 'revenue']);
        $this->saleOn('2026-09-15 10:00:00');

        // IRPJ: 61,80 × 8% = 4,94 × 15% = 0,74; CSLL: 61,80 × 12% = 7,42 × 9% = 0,67.
        $est = $this->item('2026-09', 'irpj_csll_estimate');
        $this->assertSame([74, 67, '2026-10-30'], [$est['details']['irpj_due_cents'], $est['details']['csll_due_cents'], $est['due_date']]);
        $this->assertSame(['DARF 2362', 'DARF 2484'], array_column($est['guides'], 'code'));
        $this->assertNull($this->item('2026-09', 'irpj_csll'));
    }

    public function test_balancete_de_suspensao_e_reducao(): void
    {
        $this->regime('real', ['irpj_period' => 'annual_estimate', 'estimate_method' => 'balance']);
        $this->saleOn('2026-09-15 10:00:00');
        $this->assertSame(['Informe o lucro contábil acumulado (balancete) no LALUR/LACS para usar a suspensão/redução.'], $this->item('2026-09', 'irpj_csll_estimate')['errors']);

        // Prejuízo acumulado no ano: estimativa suspensa.
        $this->lalur('2026-09', 'accounting_profit', 'both', -1_000_00);
        $suspended = $this->item('2026-09', 'irpj_csll_estimate');
        $this->assertSame([0, []], [$suspended['amount_cents'], $suspended['guides']]);
        $this->assertStringContainsString('suspensão', $suspended['warnings'][0]);

        // Lucro acumulado pequeno: paga o menor (redução) — IRPJ 15% × 3,00 = 0,45 < 0,74 da receita.
        $this->lalur('2026-09', 'accounting_profit', 'both', 1_003_00);
        $reduced = $this->item('2026-09', 'irpj_csll_estimate');
        $this->assertSame([45, 27], [$reduced['details']['irpj_due_cents'], $reduced['details']['csll_due_cents']]);
    }

    public function test_lalur_valida_valores_e_respeita_periodo_fechado(): void
    {
        $this->regime('real', ['irpj_period' => 'quarterly']);
        $this->postJson('/api/v1/fiscal/assessments/lalur', ['period' => '2026-09', 'kind' => 'addition', 'applies_to' => 'irpj', 'description' => 'x', 'amount_cents' => -5])
            ->assertStatus(422)->assertJsonValidationErrors(['amount_cents' => 'Adições, exclusões e saldos da parte B são valores positivos.'], 'error.details');
        $this->lalur('2026-09', 'accounting_profit', 'both', 1_000_00);
        $this->getJson('/api/v1/fiscal/assessments/lalur?from=2026-07&to=2026-09')->assertOk()->assertJsonCount(1, 'data.entries');

        $this->postJson('/api/v1/fiscal/assessments/close', ['period' => '2026-09', 'kind' => 'irpj_csll'])->assertCreated();
        $id = DB::table('lalur_entries')->value('id');
        $this->deleteJson("/api/v1/fiscal/assessments/lalur/{$id}")->assertStatus(422)->assertJsonValidationErrors(['period'], 'error.details');
    }
}
