<?php

namespace Tests\Feature\Finance;

use App\Modules\Finance\Models\FinancialEntry;
use Illuminate\Database\QueryException;

class SettlementTest extends FinanceTestCase
{
    public function test_baixa_parcial_e_depois_total(): void
    {
        $title = $this->title(['amount_cents' => 10000]);

        $this->settle($title, ['principal_cents' => 4000])->assertCreated()->assertJsonPath('data.status', 'partial')->assertJsonPath('data.open_cents', 6000);
        $this->settle($title, ['principal_cents' => 6000])->assertCreated()->assertJsonPath('data.status', 'paid');

        $this->assertSame(10000, $this->balance($this->bank));
    }

    public function test_titulo_a_pagar_sai_da_conta(): void
    {
        $title = $this->title(['kind' => 'payable', 'amount_cents' => 2500]);

        $this->settle($title, ['principal_cents' => 2500])->assertCreated();

        $this->assertSame(-2500, $this->balance($this->bank));
    }

    public function test_atraso_sugere_multa_e_juros_pro_rata(): void
    {
        $title = $this->title(['amount_cents' => 100000, 'due_date' => now()->subDays(15)->toDateString()]);

        // multa 2% = 2.000; juros 1% a.m. ÷ 30 × 15 dias = 500
        $this->getJson("/api/v1/finance/titles/{$title->id}/charges")->assertOk()
            ->assertJsonPath('data.days_late', 15)->assertJsonPath('data.fine_cents', 2000)->assertJsonPath('data.interest_cents', 500);

        $this->settle($title, ['principal_cents' => 100000])->assertCreated()->assertJsonPath('data.total_cents', 102500);
        $this->assertSame(102500, $this->balance($this->bank));
    }

    public function test_encargos_e_desconto_informados_substituem_a_sugestao(): void
    {
        $title = $this->title(['amount_cents' => 10000, 'due_date' => now()->subDays(10)->toDateString()]);

        $this->settle($title, ['principal_cents' => 10000, 'interest_cents' => 0, 'fine_cents' => 0, 'discount_cents' => 500])
            ->assertCreated()->assertJsonPath('data.total_cents', 9500)->assertJsonPath('data.status', 'paid');
    }

    public function test_nao_baixa_mais_que_o_valor_em_aberto(): void
    {
        $this->settle($this->title(['amount_cents' => 1000]), ['principal_cents' => 1001])
            ->assertStatus(422)->assertJsonValidationErrors(['principal_cents' => 'O valor baixado deve ser maior que zero e no máximo o valor em aberto (R$ 10,00).'], 'error.details');
    }

    public function test_caixa_fechado_nao_recebe_e_aberto_recebe_na_sessao(): void
    {
        $title = $this->title(['amount_cents' => 1500]);

        $this->settle($title, ['principal_cents' => 1500, 'account_id' => $this->cash->id])
            ->assertStatus(422)->assertJsonValidationErrors(['account_id' => 'O caixa "Caixa" está fechado. Abra o caixa antes de movimentar.'], 'error.details');

        $session = $this->postJson('/api/v1/finance/cash-sessions', ['account_id' => $this->cash->id])->assertCreated()->json('data.id');
        $this->settle($title, ['principal_cents' => 1500, 'account_id' => $this->cash->id])->assertCreated();

        $this->assertSame($session, FinancialEntry::withoutGlobalScopes()->where('account_id', $this->cash->id)->value('cash_session_id'));
    }

    public function test_estorno_devolve_o_titulo_e_o_saldo_sem_apagar_lancamentos(): void
    {
        $title = $this->title(['amount_cents' => 3000]);
        $settlement = $this->settle($title, ['principal_cents' => 3000])->json('data.settlement_id');

        $this->postJson("/api/v1/finance/settlements/{$settlement}/reverse")->assertOk()->assertJsonPath('data.status', 'open')->assertJsonPath('data.open_cents', 3000);
        $this->postJson("/api/v1/finance/settlements/{$settlement}/reverse")->assertStatus(422);

        $this->assertSame(0, $this->balance($this->bank));
        $this->assertSame(2, FinancialEntry::withoutGlobalScopes()->count());
    }

    public function test_lancamento_nao_pode_ser_apagado(): void
    {
        $this->settle($this->title(), ['principal_cents' => 10000]);

        $this->expectException(QueryException::class);
        FinancialEntry::withoutGlobalScopes()->first()->delete();
    }

    public function test_titulo_com_baixa_nao_e_cancelado(): void
    {
        $title = $this->title();
        $this->settle($title, ['principal_cents' => 100]);

        $this->postJson("/api/v1/finance/titles/{$title->id}/cancel")->assertStatus(422);
    }

    public function test_titulo_avulso_e_lista_com_total_em_aberto_e_vencidos(): void
    {
        $this->postJson('/api/v1/finance/titles', ['kind' => 'payable', 'description' => 'Aluguel de dezembro', 'amount_cents' => 250000,
            'due_date' => now()->subDay()->toDateString(), 'category_id' => $this->category('rent')])->assertCreated()->assertJsonPath('data.overdue', true);

        $this->getJson('/api/v1/finance/titles?kind=payable&status=overdue')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('meta.open_total_cents', 250000);
    }
}
