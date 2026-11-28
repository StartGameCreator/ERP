<?php

namespace Tests\Feature\Trade;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\TradeScenario;
use Tests\TestCase;

class PurchaseFlowTest extends TestCase
{
    use RefreshDatabase, TradeScenario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTrade();
    }

    private function createPurchase(array $items, array $extra = []): TestResponse
    {
        return $this->actingAs($this->user, 'sanctum')->postJson('/api/v1/purchase-orders', $extra + [
            'branch_id' => $this->branch->id, 'supplier_id' => $this->supplier->id, 'items' => $items,
        ]);
    }

    public function test_receber_da_entrada_no_estoque_e_atualiza_o_custo_medio(): void
    {
        $first = $this->createPurchase([['product_id' => $this->bolo->id, 'quantity' => '10', 'unit_cost_cents' => 1000]])->json('data.id');
        $this->postJson("/api/v1/purchase-orders/{$first}/receive")->assertOk()->assertJsonPath('data.status', 'received');
        $this->assertSame(1000, $this->bolo->fresh()->cost_cents);

        $second = $this->createPurchase([['product_id' => $this->bolo->id, 'quantity' => '30', 'unit_cost_cents' => 2000]], ['branch_id' => $this->branch2->id])
            ->assertJsonPath('data.total_cents', 60000)->json('data.id');
        $this->postJson("/api/v1/purchase-orders/{$second}/send")->assertOk()->assertJsonPath('data.status', 'sent');
        $this->postJson("/api/v1/purchase-orders/{$second}/receive")->assertOk();

        $this->assertSame('10.000', $this->stockOf($this->bolo)[0]);
        $this->assertSame('30.000', $this->stockOf($this->bolo, $this->branch2)[0]);
        $this->assertSame(1750, $this->bolo->fresh()->cost_cents); // (10×10,00 + 30×20,00) ÷ 40
    }

    public function test_pedido_recebido_nao_e_cancelado_nem_recebido_de_novo(): void
    {
        $id = $this->createPurchase([['product_id' => $this->bolo->id, 'quantity' => '1', 'unit_cost_cents' => 100]])->json('data.id');
        $this->postJson("/api/v1/purchase-orders/{$id}/receive");

        $this->postJson("/api/v1/purchase-orders/{$id}/cancel")->assertStatus(422);
        $this->postJson("/api/v1/purchase-orders/{$id}/receive")->assertStatus(422);
        $this->assertSame('1.000', $this->stockOf($this->bolo)[0]);
    }

    public function test_devolucao_de_compra_sai_do_estoque_ate_o_recebido(): void
    {
        $id = $this->createPurchase([['product_id' => $this->pao->id, 'quantity' => '5', 'unit_cost_cents' => 800]])->json('data.id');
        $this->postJson("/api/v1/purchase-orders/{$id}/receive");

        $this->postJson("/api/v1/purchase-orders/{$id}/returns", ['reason' => 'Farinha vencida', 'items' => [['product_id' => $this->pao->id, 'quantity' => '2']]])
            ->assertCreated()->assertJsonPath('data.total_cents', 1600);
        $this->assertSame('3.000', $this->stockOf($this->pao)[0]);

        $this->postJson("/api/v1/purchase-orders/{$id}/returns", ['reason' => 'x', 'items' => [['product_id' => $this->pao->id, 'quantity' => '3.1']]])
            ->assertStatus(422)->assertJsonValidationErrors(['items.0.quantity'], 'error.details');
    }

    public function test_devolucao_de_compra_respeita_o_saldo_disponivel(): void
    {
        $id = $this->createPurchase([['product_id' => $this->bolo->id, 'quantity' => '5', 'unit_cost_cents' => 100]])->json('data.id');
        $this->postJson("/api/v1/purchase-orders/{$id}/receive");
        $this->postJson('/api/v1/stock/adjustments', ['branch_id' => $this->branch->id, 'product_id' => $this->bolo->id, 'direction' => 'out', 'quantity' => '4', 'notes' => 'Vendido no balcão']);

        $this->postJson("/api/v1/purchase-orders/{$id}/returns", ['reason' => 'x', 'items' => [['product_id' => $this->bolo->id, 'quantity' => '3']]])
            ->assertStatus(422)->assertJsonPath('error.code', 'INSUFFICIENT_STOCK');
    }

    public function test_so_pessoa_com_papel_de_fornecedor(): void
    {
        $this->createPurchase([['product_id' => $this->bolo->id, 'quantity' => '1', 'unit_cost_cents' => 100]], ['supplier_id' => $this->customer->id])
            ->assertStatus(422)->assertJsonValidationErrors(['supplier_id'], 'error.details');
    }

    public function test_funcionario_ve_compras_mas_nao_recebe(): void
    {
        $id = $this->createPurchase([['product_id' => $this->bolo->id, 'quantity' => '1', 'unit_cost_cents' => 100]])->json('data.id');
        $employee = $this->tenantUser($this->tenant, ['purchases.view']);

        $this->actingAs($employee, 'sanctum')->getJson("/api/v1/purchase-orders/{$id}")->assertOk();
        $this->actingAs($employee, 'sanctum')->postJson("/api/v1/purchase-orders/{$id}/receive")->assertStatus(403);
    }
}
