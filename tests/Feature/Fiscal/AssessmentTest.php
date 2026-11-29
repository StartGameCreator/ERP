<?php

namespace Tests\Feature\Fiscal;

use App\Modules\Finance\Models\Title;
use Illuminate\Support\Facades\DB;

/** Apuração do Simples e do MEI: receita do mês, RBT12, fechamento com guia, mês travado e reabertura. */
class AssessmentTest extends FiscalTestCase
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

    /** Pedido faturado na data atual: pão 2 kg (31,80) + bolo (30,00) = R$ 61,80. */
    private function invoicedSale(): string
    {
        $id = $this->postJson('/api/v1/sales-orders', ['type' => 'order', 'branch_id' => $this->branch->id, 'customer_id' => $this->contributorGo->id,
            'items' => [['product_id' => $this->pao->id, 'quantity' => '2'], ['product_id' => $this->bolo->id, 'quantity' => '1']]])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/sales-orders/{$id}/confirm")->assertOk();
        $this->postJson("/api/v1/sales-orders/{$id}/invoice")->assertOk();

        return $id;
    }

    /** Receita de R$ 40.000 por mês (fora do sistema) de out/2025 a set/2026 → RBT12 de R$ 480.000. */
    private function history(): void
    {
        $months = [];
        for ($m = 10; $m <= 21; $m++) {
            $months[] = ['period' => sprintf('%d-%02d', $m <= 12 ? 2025 : 2026, $m <= 12 ? $m : $m - 12), 'external_revenue_cents' => 40_000_00, 'payroll_cents' => 0];
        }
        $this->putJson('/api/v1/fiscal/assessments/inputs', ['months' => $months])->assertOk();
    }

    public function test_simples_previa_fecha_gera_guia_e_trava_o_mes(): void
    {
        $this->regime('simples', ['simples_annexes' => ['I'], 'valid_from' => '2025-01-01']);
        $this->history();
        $this->travelTo('2026-10-15 10:00:00');
        $this->invoicedSale();
        $this->travelTo('2026-11-28 10:00:00');

        // 3ª faixa do Anexo I: (480.000 × 9,5% − 13.860) ÷ 480.000 = 6,6125% × R$ 61,80 = R$ 4,09.
        $this->getJson('/api/v1/fiscal/assessments?period=2026-10')->assertOk()
            ->assertJsonPath('data.assessments.0.kind', 'simples')
            ->assertJsonPath('data.assessments.0.details.rbt12_cents', 480_000_00)
            ->assertJsonPath('data.assessments.0.details.revenue_cents', 61_80)
            ->assertJsonPath('data.assessments.0.details.annexes.0.bracket', 3)
            ->assertJsonPath('data.assessments.0.details.annexes.0.effective_rate', '6.612500')
            ->assertJsonPath('data.assessments.0.amount_cents', 4_09)
            ->assertJsonPath('data.assessments.0.due_date', '2026-11-20')
            ->assertJsonPath('data.assessments.0.closed', null);

        $this->postJson('/api/v1/fiscal/assessments/close', ['period' => '2026-10', 'kind' => 'simples'])->assertCreated()->assertJsonPath('data.assessments.0.closed.amount_cents', 4_09);
        $title = Title::withoutGlobalScopes()->where('description', 'DAS Simples Nacional 10/2026')->sole();
        $this->assertSame(['payable', 4_09, '2026-11-20'], [$title->kind, $title->amount_cents, $title->due_date->toDateString()]);
        $this->postJson('/api/v1/fiscal/assessments/close', ['period' => '2026-10', 'kind' => 'simples'])
            ->assertStatus(422)->assertJsonValidationErrors(['period' => 'Este mês já foi fechado.'], 'error.details');

        // Mês fechado não recebe faturamento.
        $this->travelTo('2026-10-31 18:00:00');
        $draft = $this->postJson('/api/v1/sales-orders', ['type' => 'order', 'branch_id' => $this->branch->id, 'customer_id' => $this->contributorGo->id, 'items' => [['product_id' => $this->bolo->id, 'quantity' => '1']]])->json('data.id');
        $this->postJson("/api/v1/sales-orders/{$draft}/confirm")->assertOk();
        $this->postJson("/api/v1/sales-orders/{$draft}/invoice")
            ->assertStatus(422)->assertJsonValidationErrors(['period' => 'O mês 10/2026 já foi apurado e fechado. Reabra a apuração para alterar.'], 'error.details');
    }

    public function test_reabrir_exige_motivo_cancela_a_guia_e_nao_vale_com_guia_paga(): void
    {
        $this->regime('simples', ['simples_annexes' => ['I'], 'valid_from' => '2025-01-01']);
        $this->travelTo('2026-10-15 10:00:00');
        $this->invoicedSale();
        $this->travelTo('2026-11-28 10:00:00');
        $this->postJson('/api/v1/fiscal/assessments/close', ['period' => '2026-10', 'kind' => 'simples'])->assertCreated();
        $assessment = DB::table('tax_assessments')->sole();

        $this->postJson("/api/v1/fiscal/assessments/{$assessment->id}/reopen", ['reason' => 'curto'])->assertStatus(422);
        $this->postJson("/api/v1/fiscal/assessments/{$assessment->id}/reopen", ['reason' => 'Venda lançada no mês errado'])->assertOk();
        $this->assertSame('canceled', Title::withoutGlobalScopes()->find($assessment->title_id)->status);
        $this->assertTrue(DB::table('audit_logs')->where('event', 'tax_assessment.reopened')->exists());

        $this->postJson('/api/v1/fiscal/assessments/close', ['period' => '2026-10', 'kind' => 'simples'])->assertCreated();
        $second = DB::table('tax_assessments')->where('status', 'closed')->sole();
        Title::withoutGlobalScopes()->whereKey($second->title_id)->update(['status' => 'paid', 'paid_cents' => $second->amount_cents]);
        $this->postJson("/api/v1/fiscal/assessments/{$second->id}/reopen", ['reason' => 'Tentativa depois de pagar'])
            ->assertStatus(422)->assertJsonValidationErrors(['assessment'], 'error.details');
    }

    public function test_primeiro_mes_sem_historico_usa_a_receita_do_mes_vezes_12(): void
    {
        $this->regime('simples', ['simples_annexes' => ['I']]);
        $this->travelTo('2026-10-15 10:00:00');
        $this->invoicedSale();
        $this->travelTo('2026-11-28 10:00:00');

        $this->getJson('/api/v1/fiscal/assessments?period=2026-10')->assertOk()
            ->assertJsonPath('data.assessments.0.details.rbt12_cents', 61_80 * 12)->assertJsonPath('data.assessments.0.details.rbt12_method', 'first_month')
            ->assertJsonPath('data.assessments.0.amount_cents', 2_47); // 61,80 × 4% (1ª faixa)
    }

    public function test_mei_das_fixo_e_salario_minimo_nao_cadastrado(): void
    {
        $this->regime('mei', ['valid_from' => '2025-01-01']);
        $this->travelTo('2025-05-10 10:00:00');
        $this->invoicedSale();
        $this->travelTo('2025-06-05 10:00:00');

        $this->getJson('/api/v1/fiscal/assessments?period=2025-05')->assertOk()
            ->assertJsonPath('data.assessments.0.kind', 'mei')->assertJsonPath('data.assessments.0.amount_cents', 76_90)->assertJsonPath('data.assessments.0.details.components.icms_cents', 1_00)
            ->assertJsonPath('data.assessments.0.details.limit_cents', 6_750_00 * 8); // início em maio: 8 meses no ano

        $this->travelTo('2026-11-28 10:00:00');
        $this->getJson('/api/v1/fiscal/assessments?period=2026-10')->assertOk()
            ->assertJsonPath('data.assessments.0.errors.0', 'Salário mínimo de 2026 não cadastrado (base do DAS-MEI). A plataforma precisa informá-lo em Regras fiscais → Parâmetros.');
        $this->postJson('/api/v1/fiscal/assessments/close', ['period' => '2026-10', 'kind' => 'mei'])->assertStatus(422);

        $this->actingAs($this->platformAdmin(), 'sanctum');
        $this->postJson('/api/v1/fiscal/parameters', ['key' => 'minimum_wage', 'valid_from' => '2026-01-01', 'value' => 1_600_00, 'legal_act' => 'Decreto (exemplo de teste)'])->assertOk();
        $this->actingAs($this->user, 'sanctum');
        $this->getJson('/api/v1/fiscal/assessments?period=2026-10')->assertOk()->assertJsonPath('data.assessments.0.errors', [])->assertJsonPath('data.assessments.0.amount_cents', 80_00 + 1_00);
    }

    public function test_lucro_real_ainda_nao_e_mes_aberto_nao_fecha(): void
    {
        $this->regime('real', ['irpj_period' => 'quarterly']);
        $this->getJson('/api/v1/fiscal/assessments?period=2026-10')->assertStatus(422)
            ->assertJsonValidationErrors(['period' => 'A apuração do Lucro Real chega na próxima parte da etapa 9.6 (9.6C).'], 'error.details');

        $this->postJson('/api/v1/fiscal/assessments/close', ['period' => '2026-11', 'kind' => 'icms'])
            ->assertStatus(422)->assertJsonValidationErrors(['period' => 'Só é possível fechar um mês encerrado.'], 'error.details');
    }

    public function test_so_quem_gerencia_fecha_e_so_a_plataforma_cadastra_parametros(): void
    {
        $this->regime('simples', ['simples_annexes' => ['I']]);
        $this->actingAs($this->tenantUser($this->tenant, ['fiscal.view']), 'sanctum');

        $this->getJson('/api/v1/fiscal/assessments?period=2026-10')->assertOk();
        $this->postJson('/api/v1/fiscal/assessments/close', ['period' => '2026-10', 'kind' => 'simples'])->assertForbidden();
        $this->postJson('/api/v1/fiscal/parameters', ['key' => 'minimum_wage', 'valid_from' => '2026-01-01', 'value' => 1, 'legal_act' => 'x'])->assertForbidden();
    }
}
