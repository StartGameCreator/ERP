<?php

namespace Tests\Feature\Finance;

use App\Modules\Finance\Models\FinancialEntry;

class AccountsAndCashTest extends FinanceTestCase
{
    public function test_empresa_nova_tem_plano_de_contas_e_conta_caixa(): void
    {
        $this->getJson('/api/v1/finance/categories')->assertOk()->assertJsonFragment(['name' => 'Vendas', 'type' => 'income'])->assertJsonFragment(['name' => 'Aluguel', 'type' => 'expense']);
        $this->getJson('/api/v1/finance/accounts')->assertOk()->assertJsonFragment(['name' => 'Caixa', 'type' => 'cash', 'balance_cents' => 0]);
    }

    public function test_fechamento_lanca_a_quebra_de_caixa(): void
    {
        $session = $this->postJson('/api/v1/finance/cash-sessions', ['account_id' => $this->cash->id])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/finance/accounts/{$this->cash->id}/entries", ['direction' => 'in', 'amount_cents' => 10000, 'entry_date' => now()->toDateString(), 'category_id' => $this->category('other_income'), 'description' => 'Troco inicial'])->assertCreated();

        $this->postJson("/api/v1/finance/cash-sessions/{$session}/close", ['counted_cents' => 9500])->assertOk()
            ->assertJsonPath('data.expected_cents', 10000)->assertJsonPath('data.difference_cents', -500)->assertJsonPath('data.status', 'closed');

        $this->assertSame(9500, $this->balance($this->cash));
        $this->assertDatabaseHas('financial_entries', ['origin' => 'cash_difference', 'direction' => 'out', 'amount_cents' => 500]);
    }

    public function test_caixa_nao_abre_duas_vezes_e_conta_bancaria_nao_tem_caixa(): void
    {
        $this->postJson('/api/v1/finance/cash-sessions', ['account_id' => $this->cash->id])->assertCreated();

        $this->postJson('/api/v1/finance/cash-sessions', ['account_id' => $this->cash->id])->assertStatus(422);
        $this->postJson('/api/v1/finance/cash-sessions', ['account_id' => $this->bank->id])->assertStatus(422);
    }

    public function test_transferencia_entre_contas(): void
    {
        $this->postJson('/api/v1/finance/cash-sessions', ['account_id' => $this->cash->id]);

        $this->postJson('/api/v1/finance/transfers', ['from_account_id' => $this->bank->id, 'to_account_id' => $this->cash->id, 'amount_cents' => 20000, 'entry_date' => now()->toDateString()])->assertCreated();

        $this->assertSame([-20000, 20000], [$this->balance($this->bank), $this->balance($this->cash)]);
        $this->assertSame(1, FinancialEntry::withoutGlobalScopes()->distinct()->count('transfer_id'));
    }

    public function test_lancamento_avulso_exige_categoria(): void
    {
        $this->postJson("/api/v1/finance/accounts/{$this->bank->id}/entries", ['direction' => 'out', 'amount_cents' => 1590, 'entry_date' => now()->toDateString(), 'description' => 'Tarifa'])
            ->assertStatus(422)->assertJsonValidationErrors(['category_id'], 'error.details');
    }

    public function test_extrato_da_conta_traz_saldo_anterior(): void
    {
        $this->postJson("/api/v1/finance/accounts/{$this->bank->id}/entries", ['direction' => 'in', 'amount_cents' => 5000, 'entry_date' => now()->subMonth()->toDateString(), 'category_id' => $this->category('other_income'), 'description' => 'Antigo']);
        $this->postJson("/api/v1/finance/accounts/{$this->bank->id}/entries", ['direction' => 'out', 'amount_cents' => 1000, 'entry_date' => now()->toDateString(), 'category_id' => $this->category('bank_fees'), 'description' => 'Tarifa']);

        $this->getJson("/api/v1/finance/accounts/{$this->bank->id}/statement?from=".now()->startOfDay()->toDateString())->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('meta.previous_balance_cents', 5000)->assertJsonPath('meta.balance_cents', 4000);
    }

    public function test_fluxo_de_caixa_soma_realizado_previsto_e_projeta_o_saldo(): void
    {
        $this->settle($this->title(['amount_cents' => 10000]), ['principal_cents' => 10000]);       // realizado +100
        $this->title(['amount_cents' => 3000, 'due_date' => now()->addDays(2)->toDateString()]);           // previsto +30
        $this->title(['kind' => 'payable', 'amount_cents' => 1000, 'due_date' => now()->addDays(2)->toDateString()]); // previsto −10
        $this->title(['amount_cents' => 700, 'due_date' => now()->subMonths(2)->toDateString()]);          // vencido antes do período

        $report = $this->getJson('/api/v1/finance/cash-flow?group=day&from='.now()->toDateString().'&to='.now()->addDays(2)->toDateString())->assertOk()->json('data');

        $this->assertSame([0, 700, 0], [$report['opening_balance'], $report['overdue_receivable'], $report['overdue_payable']]);
        $this->assertSame([10000, 0, 2000], array_column($report['periods'], 'net'));
        $this->assertSame(12000, $report['closing_projected']);
    }

    public function test_sem_o_modulo_financeiro_responde_403(): void
    {
        $this->tenant->forceFill(['modules' => ['estoque']])->save();

        $this->getJson('/api/v1/finance/titles?kind=receivable')->assertStatus(403);
    }

    public function test_operador_de_caixa_abre_o_caixa_mas_nao_baixa_titulos(): void
    {
        $operator = $this->tenantUser($this->tenant, ['cash.operate']);
        $this->actingAs($operator, 'sanctum');

        $this->postJson('/api/v1/finance/cash-sessions', ['account_id' => $this->cash->id])->assertCreated();
        $this->settle($this->title(), ['principal_cents' => 100])->assertStatus(403);
    }

    public function test_categoria_do_sistema_muda_o_nome_mas_nao_o_tipo(): void
    {
        $sales = $this->category('sales');

        $this->putJson("/api/v1/finance/categories/{$sales}", ['name' => 'Vendas de balcão', 'type' => 'income'])->assertOk()->assertJsonPath('data.name', 'Vendas de balcão');
        $this->putJson("/api/v1/finance/categories/{$sales}", ['name' => 'Vendas', 'type' => 'expense'])->assertStatus(422);
        $this->deleteJson("/api/v1/finance/categories/{$sales}")->assertStatus(422);
    }
}
