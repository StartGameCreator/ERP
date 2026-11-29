<?php

namespace Tests\Feature\Finance;

use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\Title;
use App\Modules\Finance\Services\TitleService;
use App\Modules\MasterData\Models\PaymentMethod;
use App\Modules\MasterData\Models\PaymentTerm;
use App\Modules\Trade\Models\SalesOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\TradeScenario;
use Tests\TestCase;

/**
 * Testes financeiros (transversal): o dinheiro fecha em todo caminho — parcelas somam o total, caixa bate com o que
 * entrou e saiu, baixas parciais com juros e desconto, e o desconto da venda não perde centavos entre os itens.
 */
class FinancialIntegrityTest extends TestCase
{
    use RefreshDatabase, TradeScenario;

    private string $session;

    private FinancialAccount $cashAccount;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTrade(['pos.sell', 'cash.operate', 'stock.view', 'stock.manage', 'finance.view', 'finance.manage']);
        $this->tenant->forceFill(['modules' => ['estoque', 'financeiro', 'pdv']])->save();
        $this->actingAs($this->user, 'sanctum');
        $this->putStock($this->bolo, '100');
        $this->cashAccount = FinancialAccount::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('type', 'cash')->sole();
        $this->session = $this->postJson('/api/v1/finance/cash-sessions', ['account_id' => $this->cashAccount->id])->assertCreated()->json('data.id');
    }

    private function method(string $type): string
    {
        return PaymentMethod::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('type', $type)->firstOrFail()->id;
    }

    private function sell(int $qty, array $payments, int $discount = 0): SalesOrder
    {
        $id = $this->postJson('/api/v1/pos/sales', ['branch_id' => $this->branch->id, 'cash_session_id' => $this->session, 'document' => 'none', 'discount_cents' => $discount,
            'items' => [['product_id' => $this->bolo->id, 'quantity' => (string) $qty]], 'payments' => $payments])->assertCreated()->json('data.id');

        return SalesOrder::withoutGlobalScopes()->with('items')->findOrFail($id);
    }

    public function test_parcelas_sempre_somam_o_total_e_a_sobra_vai_na_primeira(): void
    {
        $titles = app(TitleService::class);
        foreach ([1, 99, 100, 1001, 99_999, 1_234_567] as $total) {
            foreach ([1, 2, 3, 7, 12] as $count) {
                $term = new PaymentTerm(['tenant_id' => $this->tenant->id, 'name' => "{$count}x", 'installments' => array_map(fn ($i) => $i * 30, range(1, $count))]);
                $parcels = $titles->installments('receivable', $this->tenant->id, $this->branch->id, $this->customer->id, $total, Carbon::parse('2026-12-01'), $term, null, 'Teste', null);
                $amounts = $parcels->pluck('amount_cents')->all();
                $this->assertSame($total, array_sum($amounts), "{$total} em {$count}x");
                $this->assertCount($count, $amounts);
                $this->assertLessThanOrEqual($count - 1, max($amounts) - min($amounts), "parcelas desiguais em {$total}/{$count}");
                $this->assertSame(max($amounts), $amounts[0]);
            }
        }
    }

    public function test_caixa_fecha_exato_com_vendas_em_dinheiro_troco_e_outras_formas(): void
    {
        $opening = $this->cashAccount->fresh()->balance();
        $a = $this->sell(1, [['payment_method_id' => $this->method('cash'), 'amount_cents' => 50_00]]);                                       // 30 + troco 20
        $b = $this->sell(2, [['payment_method_id' => $this->method('pix'), 'amount_cents' => 60_00]]);                                        // sem dinheiro
        $c = $this->sell(3, [['payment_method_id' => $this->method('credit_card'), 'amount_cents' => 40_00], ['payment_method_id' => $this->method('cash'), 'amount_cents' => 100_00]]); // 90: 40 cartão + 50 dinheiro, troco 50

        $this->assertSame([30_00, 60_00, 90_00], [$a->total_cents, $b->total_cents, $c->total_cents]);
        // Dinheiro que ficou na gaveta: 30 + 50 (troco já descontado).
        $this->assertSame($opening + 30_00 + 50_00, $this->cashAccount->fresh()->balance());
        // Cada venda gera títulos a receber que somam o valor exato dela; o dinheiro entra quitado e Pix/cartão
        // (sem cobrança online) ficam em aberto até a conciliação.
        foreach ([[$a, 30_00], [$b, 0], [$c, 50_00]] as [$order, $paidInCash]) {
            $titles = Title::withoutGlobalScopes()->where('document_id', $order->id)->get();
            $this->assertSame($order->total_cents, (int) $titles->sum('amount_cents'));
            $this->assertSame($paidInCash, (int) $titles->sum('paid_cents'));
        }

        $closed = $this->postJson("/api/v1/finance/cash-sessions/{$this->session}/close", ['counted_cents' => $opening + 80_00])->assertOk()->json('data');
        $this->assertSame([$opening + 80_00, 0], [$closed['expected_cents'], $closed['difference_cents']]);
    }

    public function test_baixa_parcial_com_juros_e_desconto_fecha_no_titulo_e_na_conta(): void
    {
        $title = $this->postJson('/api/v1/finance/titles', ['kind' => 'receivable', 'person_id' => $this->customer->id, 'description' => 'Mensalidade',
            'due_date' => now()->toDateString(), 'amount_cents' => 1000_00])->assertCreated()->json('data');
        $before = $this->cashAccount->fresh()->balance();
        $settle = fn (array $data) => $this->postJson("/api/v1/finance/titles/{$title['id']}/settle", ['account_id' => $this->cashAccount->id, 'paid_at' => now()->toDateString()] + $data);

        $settle(['principal_cents' => 400_00, 'interest_cents' => 10_00])->assertCreated()->assertJsonPath('data.total_cents', 410_00);
        $after = Title::withoutGlobalScopes()->findOrFail($title['id']);
        $this->assertSame([400_00, 'partial'], [(int) $after->paid_cents, $after->status]);
        $settle(['principal_cents' => 700_00])->assertStatus(422); // passa do saldo
        $settle(['principal_cents' => 600_00, 'discount_cents' => 50_00])->assertCreated()->assertJsonPath('data.total_cents', 550_00);
        $after->refresh();
        $this->assertSame([1000_00, 'paid'], [(int) $after->paid_cents, $after->status]);
        $this->assertSame($before + 410_00 + 550_00, $this->cashAccount->fresh()->balance());
    }

    public function test_desconto_da_venda_e_distribuido_sem_perder_centavos(): void
    {
        $order = $this->sell(3, [['payment_method_id' => $this->method('cash'), 'amount_cents' => 89_99]], 1);
        $this->assertSame(89_99, $order->total_cents);
        // O desconto do pedido fica rateado nos itens (order_discount_cents, usado na NF-e): nada se perde.
        $this->assertSame($order->total_cents, (int) $order->items->sum(fn ($i) => $i->total_cents - $i->order_discount_cents));
        $this->assertSame($order->discount_cents, (int) $order->items->sum('order_discount_cents'));
    }

    public function test_devolucao_de_venda_com_desconto_reembolsa_o_que_foi_pago(): void
    {
        // Sem módulo fiscal: 3 bolos (R$ 90) com R$ 9 de desconto no pedido = R$ 81; devolver 1 = R$ 27 (não R$ 30).
        $order = $this->sell(3, [['payment_method_id' => $this->method('cash'), 'amount_cents' => 81_00]], 9_00);
        $this->grantSalesManage();
        $refund = $this->postJson("/api/v1/sales-orders/{$order->id}/returns", ['reason' => 'Cliente desistiu', 'items' => [['product_id' => $this->bolo->id, 'quantity' => '1']]])
            ->assertCreated()->json('data.total_cents');
        $this->assertSame(27_00, $refund);
    }

    private function grantSalesManage(): void
    {
        $this->actingAs($this->tenantUser($this->tenant, ['sales.view', 'sales.manage', 'finance.view']), 'sanctum');
    }
}
