<?php

namespace Tests\Feature\Food;

use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\Title;
use App\Modules\MasterData\Models\PaymentMethod;
use App\Modules\MasterData\Models\Product;
use App\Modules\Trade\Models\SalesOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\TradeScenario;
use Tests\TestCase;

/** Food 11B: delivery e retirada (cliente, endereço, taxa de entrega, quadro de pedidos) e reservas de mesa. */
class FoodDeliveryTest extends TestCase
{
    use RefreshDatabase, TradeScenario;

    private Product $pizza;

    private string $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTrade(['pos.sell', 'products.manage', 'cash.operate', 'stock.view', 'stock.manage', 'finance.view']);
        $this->tenant->forceFill(['modules' => ['estoque', 'financeiro', 'pdv', 'food']])->save();
        $this->actingAs($this->user, 'sanctum');
        $this->pizza = Product::factory()->create(['tenant_id' => $this->tenant->id, 'code' => 'PZ', 'name' => 'Pizza', 'unit_id' => $this->bolo->unit_id, 'price_cents' => 50_00]);
        $this->putStock($this->pizza, '20');
        $cash = FinancialAccount::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('type', 'cash')->sole();
        $this->session = $this->postJson('/api/v1/finance/cash-sessions', ['account_id' => $cash->id])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/food/tables', ['branch_id' => $this->branch->id, 'from' => 1, 'to' => 4])->assertCreated();
    }

    public function test_delivery_com_taxa_de_entrega_passa_pelo_quadro_e_fecha_com_a_taxa_fora_da_nota(): void
    {
        $this->putJson('/api/v1/food/delivery-fee', ['delivery_fee_cents' => 7_00])->assertOk();
        $base = ['branch_id' => $this->branch->id, 'kind' => 'delivery', 'customer_name' => 'Maria'];
        $this->postJson('/api/v1/food/tabs', $base)->assertStatus(422)->assertJsonValidationErrors(['address'], 'error.details');
        $tab = $this->postJson('/api/v1/food/tabs', $base + ['customer_phone' => '11999990000', 'address' => ['street' => 'Rua A', 'number' => '10', 'district' => 'Centro']])
            ->assertCreated()->json('data');
        $this->assertSame(['delivery', 'Maria', 'received', 7_00, '0'], [$tab['kind'], $tab['label'], $tab['delivery_status'], $tab['delivery_fee_cents'], $tab['service_fee_pct']]);

        $tab = $this->postJson("/api/v1/food/tabs/{$tab['id']}/items", ['send' => true, 'items' => [['product_id' => $this->pizza->id, 'quantity' => 2]]])->json('data');
        $this->assertSame([100_00, 0, 7_00, 107_00], [$tab['bill']['items_cents'], $tab['bill']['service_fee_cents'], $tab['bill']['delivery_fee_cents'], $tab['bill']['total_cents']]);

        // Fica no quadro de pedidos (não nas comandas avulsas do salão), já em preparo.
        $this->assertSame([], $this->getJson("/api/v1/food/floor?branch_id={$this->branch->id}")->json('data.loose_tabs'));
        $board = $this->getJson("/api/v1/food/delivery?branch_id={$this->branch->id}")->assertOk()->json('data');
        $this->assertSame([['Maria', 'preparing', 100_00, 1]], array_map(fn ($t) => [$t['customer_name'], $t['delivery_status'], $t['items_cents'], $t['pending_kitchen']], $board));

        $cash = PaymentMethod::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('type', 'cash')->sole();
        $close = fn (int $amount) => $this->postJson("/api/v1/food/tabs/{$tab['id']}/close", ['cash_session_id' => $this->session, 'document' => 'none',
            'payments' => [['payment_method_id' => $cash->id, 'amount_cents' => $amount]]]);
        $close(100_00)->assertStatus(422); // faltou a taxa de entrega
        $order = SalesOrder::withoutGlobalScopes()->findOrFail($close(107_00)->assertCreated()->json('data.order_id'));
        $this->assertSame([100_00, 7_00, 0], [$order->total_cents, $order->delivery_fee_cents, $order->service_fee_cents]);
        $this->assertSame(107_00, (int) Title::withoutGlobalScopes()->where('document_id', $order->id)->sum('paid_cents'));

        // Pago, ainda segue no quadro até a entrega.
        $this->postJson("/api/v1/food/tabs/{$tab['id']}/delivery-status", ['driver' => 'João'])->assertOk()->assertJsonPath('data.delivery_status', 'dispatched')->assertJsonPath('data.driver', 'João');
        $this->postJson("/api/v1/food/tabs/{$tab['id']}/delivery-status")->assertOk()->assertJsonPath('data.delivery_status', 'delivered');
        $this->postJson("/api/v1/food/tabs/{$tab['id']}/delivery-status")->assertStatus(422);
        $this->assertSame(['delivered'], array_column($this->getJson("/api/v1/food/delivery?branch_id={$this->branch->id}")->json('data'), 'delivery_status'));
    }

    public function test_retirada_e_balcao_sem_taxas_e_mesa_nao_entra_no_quadro(): void
    {
        $this->postJson('/api/v1/food/tabs', ['branch_id' => $this->branch->id, 'kind' => 'takeout'])->assertStatus(422)->assertJsonValidationErrors(['customer_name'], 'error.details');
        $takeout = $this->postJson('/api/v1/food/tabs', ['branch_id' => $this->branch->id, 'kind' => 'takeout', 'customer_name' => 'Ana'])->assertCreated()->json('data');
        $this->assertSame(['received', 0, null], [$takeout['delivery_status'], $takeout['delivery_fee_cents'], $takeout['address']]);
        $counter = $this->postJson('/api/v1/food/tabs', ['branch_id' => $this->branch->id, 'kind' => 'counter', 'label' => 'Senha 12'])->assertCreated()->json('data');
        $this->assertSame([null, '0'], [$counter['delivery_status'], $counter['service_fee_pct']]);
        $this->postJson("/api/v1/food/tabs/{$counter['id']}/delivery-status")->assertStatus(422);

        $this->assertSame(['Ana'], array_column($this->getJson("/api/v1/food/delivery?branch_id={$this->branch->id}")->json('data'), 'customer_name'));
        $this->assertSame(['Senha 12'], array_column($this->getJson("/api/v1/food/floor?branch_id={$this->branch->id}")->json('data.loose_tabs'), 'label'));
    }

    public function test_reserva_bloqueia_a_mesa_no_horario_e_ao_acomodar_abre_a_comanda(): void
    {
        $tables = collect($this->getJson("/api/v1/food/floor?branch_id={$this->branch->id}")->json('data.tables'));
        $two = $tables->firstWhere('number', 2)['id'];
        $when = today()->addDay()->setTime(20, 0);
        $reservation = $this->postJson('/api/v1/food/reservations', ['branch_id' => $this->branch->id, 'table_id' => $two, 'name' => 'Família Souza',
            'phone' => '11988887777', 'people' => 4, 'reserved_for' => $when->toIso8601String()])->assertCreated()->json('data');
        $this->postJson('/api/v1/food/reservations', ['branch_id' => $this->branch->id, 'table_id' => $two, 'name' => 'Outro', 'people' => 2,
            'reserved_for' => $when->copy()->addHour()->toIso8601String()])->assertStatus(422)->assertJsonValidationErrors(['table_id'], 'error.details');
        $other = $this->postJson('/api/v1/food/reservations', ['branch_id' => $this->branch->id, 'name' => 'Pedro', 'people' => 2,
            'reserved_for' => $when->copy()->addHour()->toIso8601String()])->assertCreated()->json('data');

        $day = $this->getJson("/api/v1/food/reservations?branch_id={$this->branch->id}&date={$when->toDateString()}")->assertOk()->json('data');
        $this->assertSame([['Família Souza', 2], ['Pedro', null]], array_map(fn ($r) => [$r['name'], $r['table']['number'] ?? null], $day));
        $this->assertSame([], $this->getJson("/api/v1/food/reservations?branch_id={$this->branch->id}")->json('data'));

        $seated = $this->postJson("/api/v1/food/reservations/{$reservation['id']}/seat")->assertCreated()->json('data');
        $tab = $this->getJson("/api/v1/food/tabs/{$seated['tab_id']}")->json('data');
        $this->assertSame([2, 'Família Souza', 4], [$tab['table']['number'], $tab['label'], $tab['people']]);
        $this->postJson("/api/v1/food/reservations/{$reservation['id']}/seat")->assertStatus(422);
        $this->putJson("/api/v1/food/reservations/{$reservation['id']}", ['name' => 'X', 'people' => 2, 'reserved_for' => $when->toIso8601String()])->assertStatus(422);

        $this->postJson("/api/v1/food/reservations/{$other['id']}/finish", ['status' => 'no_show'])->assertOk()->assertJsonPath('data.status', 'no_show');
        $this->postJson("/api/v1/food/reservations/{$other['id']}/finish", ['status' => 'canceled'])->assertStatus(422);
    }
}
