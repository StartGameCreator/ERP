<?php

namespace Tests\Feature\Finance;

use App\Modules\Finance\Models\Title;
use App\Modules\MasterData\Models\PaymentTerm;

/** Vendas faturadas e compras recebidas viram contas a receber/pagar; devoluções abatem. */
class TitlesFromTradeTest extends FinanceTestCase
{
    private function invoicedOrder(int $unitCents, ?string $termName = null): string
    {
        $this->putStock($this->bolo, '50');
        $term = $termName ? PaymentTerm::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('name', $termName)->value('id') : null;
        $id = $this->postJson('/api/v1/sales-orders', ['type' => 'order', 'branch_id' => $this->branch->id, 'customer_id' => $this->customer->id, 'payment_term_id' => $term,
            'items' => [['product_id' => $this->bolo->id, 'quantity' => '1', 'unit_price_cents' => $unitCents]]])->json('data.id');
        $this->postJson("/api/v1/sales-orders/{$id}/confirm");
        $this->postJson("/api/v1/sales-orders/{$id}/invoice")->assertOk();

        return $id;
    }

    public function test_venda_faturada_gera_parcelas_pela_condicao_de_pagamento(): void
    {
        $this->invoicedOrder(10000, '30/60/90');

        $titles = Title::withoutGlobalScopes()->where('kind', 'receivable')->orderBy('installment')->get();
        $this->assertSame([3334, 3333, 3333], $titles->pluck('amount_cents')->all());
        $this->assertSame([now()->addDays(30)->toDateString(), now()->addDays(60)->toDateString(), now()->addDays(90)->toDateString()], $titles->map(fn ($t) => $t->due_date->toDateString())->all());
        $this->assertSame($this->customer->id, $titles->first()->person_id);
        $this->assertSame($this->category('sales'), $titles->first()->category_id);
        $this->assertStringContainsString('(1/3)', $titles->first()->description);
    }

    public function test_sem_condicao_de_pagamento_gera_titulo_a_vista(): void
    {
        $this->invoicedOrder(5000);

        $this->assertSame([[5000, now()->toDateString()]], Title::withoutGlobalScopes()->get()->map(fn ($t) => [$t->amount_cents, $t->due_date->toDateString()])->all());
    }

    public function test_sem_o_modulo_financeiro_nao_gera_titulos(): void
    {
        $this->tenant->forceFill(['modules' => ['estoque']])->save();

        $this->invoicedOrder(5000);

        $this->assertSame(0, Title::withoutGlobalScopes()->count());
    }

    public function test_compra_recebida_gera_conta_a_pagar_para_o_fornecedor(): void
    {
        $id = $this->postJson('/api/v1/purchase-orders', ['branch_id' => $this->branch->id, 'supplier_id' => $this->supplier->id, 'items' => [['product_id' => $this->bolo->id, 'quantity' => '10', 'unit_cost_cents' => 1250]]])->json('data.id');
        $this->postJson("/api/v1/purchase-orders/{$id}/receive")->assertOk();

        $title = Title::withoutGlobalScopes()->sole();
        $this->assertSame(['payable', 12500, $this->supplier->id, $this->category('purchases')], [$title->kind, $title->amount_cents, $title->person_id, $title->category_id]);
    }

    public function test_devolucao_abate_titulo_em_aberto(): void
    {
        $id = $this->invoicedOrder(10000);

        $this->postJson("/api/v1/sales-orders/{$id}/returns", ['reason' => 'Avaria', 'items' => [['product_id' => $this->bolo->id, 'quantity' => '1']]])->assertCreated();

        $title = Title::withoutGlobalScopes()->sole();
        $this->assertSame([10000, 0, 'paid'], [$title->deducted_cents, $title->openCents(), $title->status]);
    }

    public function test_devolucao_de_venda_ja_paga_gera_valor_a_devolver_ao_cliente(): void
    {
        $id = $this->invoicedOrder(10000);
        $this->settle(Title::withoutGlobalScopes()->sole(), ['principal_cents' => 10000])->assertCreated();

        $this->postJson("/api/v1/sales-orders/{$id}/returns", ['reason' => 'Arrependimento', 'items' => [['product_id' => $this->bolo->id, 'quantity' => '1']]])->assertCreated();

        $refund = Title::withoutGlobalScopes()->where('kind', 'payable')->sole();
        $this->assertSame([10000, $this->customer->id, $this->category('customer_refund')], [$refund->amount_cents, $refund->person_id, $refund->category_id]);
    }
}
