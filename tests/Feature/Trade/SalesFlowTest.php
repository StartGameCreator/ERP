<?php

namespace Tests\Feature\Trade;

use App\Modules\Inventory\Models\StockMovement;
use App\Modules\MasterData\Models\PriceTable;
use App\Modules\MasterData\Models\PriceTableItem;
use App\Modules\Tenants\Models\Tenant;
use App\Modules\Trade\Models\SalesOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\TradeScenario;
use Tests\TestCase;

class SalesFlowTest extends TestCase
{
    use RefreshDatabase, TradeScenario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTrade();
    }

    private function createOrder(array $items, array $extra = [], string $type = 'order'): TestResponse
    {
        return $this->actingAs($this->user, 'sanctum')->postJson('/api/v1/sales-orders', $extra + [
            'type' => $type, 'branch_id' => $this->branch->id, 'customer_id' => $this->customer->id, 'items' => $items,
        ]);
    }

    private function act(string $id, string $action): TestResponse
    {
        return $this->postJson("/api/v1/sales-orders/{$id}/{$action}");
    }

    public function test_pedido_usa_preco_da_tabela_padrao_e_calcula_totais_com_descontos(): void
    {
        $default = PriceTable::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->sole();
        PriceTableItem::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'price_table_id' => $default->id, 'product_id' => $this->pao->id, 'price_cents' => 1500]);

        $this->createOrder([
            ['product_id' => $this->pao->id, 'quantity' => '2.5'],                                           // 2,5 × 15,00 = 37,50
            ['product_id' => $this->bolo->id, 'quantity' => '2', 'unit_price_cents' => 2800, 'discount_cents' => 600], // 56,00 − 6,00
        ], ['discount_cents' => 750])
            ->assertCreated()
            ->assertJsonPath('data.number', 1)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.items.0.unit_price_cents', 1500)
            ->assertJsonPath('data.items.0.total_cents', 3750)
            ->assertJsonPath('data.items.1.total_cents', 5000)
            ->assertJsonPath('data.subtotal_cents', 8750)
            ->assertJsonPath('data.total_cents', 8000);
    }

    public function test_confirmar_reserva_e_faturar_baixa_o_estoque(): void
    {
        $this->putStock($this->bolo, '10');
        $id = $this->createOrder([['product_id' => $this->bolo->id, 'quantity' => '3']])->json('data.id');

        $this->act($id, 'confirm')->assertOk()->assertJsonPath('data.status', 'confirmed');
        $this->assertSame(['10.000', '3.000'], $this->stockOf($this->bolo));

        $this->act($id, 'invoice')->assertOk()->assertJsonPath('data.status', 'invoiced');
        $this->assertSame(['7.000', '0.000'], $this->stockOf($this->bolo));
        $this->assertDatabaseHas('stock_movements', ['reason' => 'sale_invoice', 'document_type' => 'sales_order', 'document_id' => $id]);
    }

    public function test_reserva_respeita_o_saldo_disponivel_de_outros_pedidos(): void
    {
        $this->putStock($this->bolo, '5');
        $first = $this->createOrder([['product_id' => $this->bolo->id, 'quantity' => '4']])->json('data.id');
        $this->act($first, 'confirm')->assertOk();
        $second = $this->createOrder([['product_id' => $this->bolo->id, 'quantity' => '2']])->json('data.id');

        $this->act($second, 'confirm')->assertStatus(422)
            ->assertJsonPath('error.code', 'INSUFFICIENT_STOCK')
            ->assertJsonPath('error.details.available', '1.000');
        $this->assertSame('draft', SalesOrder::find($second)->status);
    }

    public function test_cancelar_pedido_confirmado_libera_a_reserva(): void
    {
        $this->putStock($this->bolo, '5');
        $id = $this->createOrder([['product_id' => $this->bolo->id, 'quantity' => '4']])->json('data.id');
        $this->act($id, 'confirm');

        $this->act($id, 'cancel')->assertOk()->assertJsonPath('data.status', 'canceled');

        $this->assertSame(['5.000', '0.000'], $this->stockOf($this->bolo));
    }

    public function test_pedido_faturado_nao_cancela_nem_altera(): void
    {
        $this->putStock($this->bolo, '5');
        $id = $this->createOrder([['product_id' => $this->bolo->id, 'quantity' => '1']])->json('data.id');
        $this->act($id, 'confirm');
        $this->act($id, 'invoice');

        $this->act($id, 'cancel')->assertStatus(422)->assertJsonValidationErrors(['status' => 'Pedido faturado não pode ser cancelado: registre uma devolução.'], 'error.details');
        $this->putJson("/api/v1/sales-orders/{$id}", ['branch_id' => $this->branch->id, 'customer_id' => $this->customer->id, 'items' => [['product_id' => $this->bolo->id, 'quantity' => '9']]])
            ->assertStatus(422);
    }

    public function test_orcamento_nao_mexe_no_estoque_e_vira_pedido(): void
    {
        $this->putStock($this->bolo, '5');
        $quote = $this->createOrder([['product_id' => $this->bolo->id, 'quantity' => '2', 'unit_price_cents' => 2500]], ['valid_until' => now()->addWeek()->toDateString()], 'quote')
            ->assertCreated()->assertJsonPath('data.type', 'quote')->json('data.id');
        $this->act($quote, 'approve')->assertOk()->assertJsonPath('data.status', 'approved');

        $order = $this->act($quote, 'convert')->assertCreated()->json('data');

        $this->assertSame(['order', 'draft', $quote, 2500], [$order['type'], $order['status'], $order['quote_id'], $order['items'][0]['unit_price_cents']]);
        $this->assertSame('converted', SalesOrder::find($quote)->status);
        $this->assertSame(['5.000', '0.000'], $this->stockOf($this->bolo));
    }

    public function test_orcamento_vencido_nao_vira_pedido(): void
    {
        $quote = $this->createOrder([['product_id' => $this->bolo->id, 'quantity' => '1']], ['valid_until' => now()->subDay()->toDateString()], 'quote')->json('data.id');

        $this->act($quote, 'convert')->assertStatus(422)->assertJsonValidationErrors(['valid_until'], 'error.details');
    }

    public function test_devolucao_volta_ao_estoque_ate_o_faturado(): void
    {
        $this->putStock($this->pao, '10');
        $id = $this->createOrder([['product_id' => $this->pao->id, 'quantity' => '4', 'unit_price_cents' => 1000, 'discount_cents' => 400]])->json('data.id');
        $this->act($id, 'confirm');
        $this->act($id, 'invoice');

        $this->postJson("/api/v1/sales-orders/{$id}/returns", ['reason' => 'Produto com defeito', 'items' => [['product_id' => $this->pao->id, 'quantity' => '1.5']]])
            ->assertCreated()->assertJsonPath('data.total_cents', 1350); // 1,5 × (36,00 / 4)
        $this->assertSame('7.500', $this->stockOf($this->pao)[0]);

        $this->postJson("/api/v1/sales-orders/{$id}/returns", ['reason' => 'De novo', 'items' => [['product_id' => $this->pao->id, 'quantity' => '3']]])
            ->assertStatus(422)->assertJsonValidationErrors(['items.0.quantity' => 'Quantidade acima do que pode ser devolvido (2.500).'], 'error.details');
        $this->getJson("/api/v1/sales-orders/{$id}")->assertJsonPath('data.items.0.returned_quantity', '1.500')->assertJsonCount(1, 'data.returns');
    }

    public function test_so_pessoa_com_papel_de_cliente_pode_comprar(): void
    {
        $this->createOrder([['product_id' => $this->bolo->id, 'quantity' => '1']], ['customer_id' => $this->supplier->id])
            ->assertStatus(422)->assertJsonValidationErrors(['customer_id'], 'error.details');
    }

    public function test_numeracao_e_separada_por_tipo_de_documento(): void
    {
        $this->createOrder([['product_id' => $this->bolo->id, 'quantity' => '1']])->assertJsonPath('data.number', 1);
        $this->createOrder([['product_id' => $this->bolo->id, 'quantity' => '1']], [], 'quote')->assertJsonPath('data.number', 1);
        $this->createOrder([['product_id' => $this->bolo->id, 'quantity' => '1']])->assertJsonPath('data.number', 2);
    }

    public function test_pedido_de_outra_empresa_responde_404(): void
    {
        $id = $this->createOrder([['product_id' => $this->bolo->id, 'quantity' => '1']])->json('data.id');
        $other = Tenant::factory()->create(['modules' => ['estoque']]);

        $this->actingAs($this->tenantUser($other, ['sales.view', 'sales.manage']), 'sanctum')->getJson("/api/v1/sales-orders/{$id}")->assertStatus(404);
        $this->postJson("/api/v1/sales-orders/{$id}/confirm")->assertStatus(404);
    }

    public function test_movimentos_ficam_ligados_ao_documento_e_ao_usuario(): void
    {
        $this->putStock($this->bolo, '2');
        $id = $this->createOrder([['product_id' => $this->bolo->id, 'quantity' => '1']])->json('data.id');
        $this->act($id, 'confirm');
        $this->act($id, 'invoice');

        $movement = StockMovement::withoutGlobalScopes()->where('reason', 'sale_invoice')->sole();
        $this->assertSame([$this->user->id, '1.000'], [$movement->user_id, (string) $movement->balance_after]);
    }
}
