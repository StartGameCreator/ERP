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

/**
 * Restaurante (11A): mesas, comanda com opções/adicionais, produção (KDS), conta com taxa de serviço e divisão e
 * fechamento como venda do PDV. Hambúrguer R$ 30,00 + ponto (obrigatório, 1) + adicionais (0 a 2: bacon R$ 4, queijo R$ 3).
 */
class FoodTest extends TestCase
{
    use RefreshDatabase, TradeScenario;

    private Product $burger;

    private Product $beer;

    private string $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTrade(['pos.sell', 'products.manage', 'cash.operate', 'stock.view', 'stock.manage', 'finance.view']);
        $this->tenant->forceFill(['modules' => ['estoque', 'financeiro', 'pdv', 'food']])->save();
        $this->actingAs($this->user, 'sanctum');
        $un = $this->bolo->unit_id;
        $this->burger = Product::factory()->create(['tenant_id' => $this->tenant->id, 'code' => 'XB', 'name' => 'Hambúrguer', 'unit_id' => $un, 'price_cents' => 30_00]);
        $this->beer = Product::factory()->create(['tenant_id' => $this->tenant->id, 'code' => 'CHOPP', 'name' => 'Chopp', 'unit_id' => $un, 'price_cents' => 12_00, 'kitchen_station' => 'bar']);
        $this->putStock($this->burger, '50');
        $this->putStock($this->beer, '50');
        $cash = FinancialAccount::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('type', 'cash')->sole();
        $this->session = $this->postJson('/api/v1/finance/cash-sessions', ['account_id' => $cash->id])->assertCreated()->json('data.id');
        $this->putJson("/api/v1/food/products/{$this->burger->id}/modifiers", ['groups' => [
            ['name' => 'Ponto', 'min_choices' => 1, 'max_choices' => 1, 'options' => [['name' => 'Mal passado', 'price_cents' => 0], ['name' => 'Ao ponto', 'price_cents' => 0]]],
            ['name' => 'Adicionais', 'min_choices' => 0, 'max_choices' => 2, 'options' => [['name' => 'Bacon', 'price_cents' => 4_00], ['name' => 'Queijo', 'price_cents' => 3_00]]],
        ]])->assertOk();
        $this->postJson('/api/v1/food/tables', ['branch_id' => $this->branch->id, 'from' => 1, 'to' => 10])->assertCreated();
    }

    private function option(string $name): string
    {
        $groups = $this->getJson("/api/v1/food/products/{$this->burger->id}/modifiers")->json('data');

        return collect($groups)->flatMap(fn ($g) => $g['options'])->firstWhere('name', $name)['id'];
    }

    private function openAtTable(int $number, int $people = 2): array
    {
        $table = collect($this->getJson("/api/v1/food/floor?branch_id={$this->branch->id}")->json('data.tables'))->firstWhere('number', $number);

        return $this->postJson('/api/v1/food/tabs', ['branch_id' => $this->branch->id, 'table_id' => $table['id'], 'people' => $people])->assertCreated()->json('data');
    }

    public function test_comanda_com_opcoes_vai_para_a_producao_por_estacao_e_fecha_como_venda(): void
    {
        $tab = $this->openAtTable(5);
        $this->assertSame(1, $tab['number']);
        $this->postJson("/api/v1/food/tabs/{$tab['id']}/items", ['items' => [['product_id' => $this->burger->id, 'quantity' => 1, 'modifier_ids' => [$this->option('Bacon')]]]])
            ->assertStatus(422)->assertJsonValidationErrors(['items.0.modifier_ids' => 'Hambúrguer: escolha 1 em "Ponto".'], 'error.details');

        $tab = $this->postJson("/api/v1/food/tabs/{$tab['id']}/items", ['send' => true, 'items' => [
            ['product_id' => $this->burger->id, 'quantity' => 2, 'modifier_ids' => [$this->option('Ao ponto'), $this->option('Bacon'), $this->option('Queijo')], 'notes' => 'sem cebola'],
            ['product_id' => $this->beer->id, 'quantity' => 3],
        ]])->assertCreated()->json('data');
        // Hambúrguer 30 + 4 + 3 = 37 × 2 = 74; chopp 12 × 3 = 36 → 110; taxa 10% = 11; total 121; 2 pessoas → 60,50.
        $burger = collect($tab['items'])->firstWhere('description', 'Hambúrguer');
        $this->assertSame([37_00, 'sent', 'cozinha'], [$burger['unit_price_cents'], $burger['status'], $burger['station']]);
        $this->assertSame([110_00, 11_00, 121_00, 60_50], [$tab['bill']['items_cents'], $tab['bill']['service_fee_cents'], $tab['bill']['total_cents'], $tab['bill']['per_person_cents']]);

        // Produção: o bar vê só o chopp; a cozinha, o hambúrguer com as opções e a observação.
        $bar = $this->getJson("/api/v1/food/kitchen?branch_id={$this->branch->id}&station=bar")->assertOk()->json('data');
        $this->assertSame(['Chopp'], array_column($bar['items'], 'description'));
        $this->assertSame(['bar', 'cozinha'], $bar['stations']);
        $kitchen = $this->getJson("/api/v1/food/kitchen?branch_id={$this->branch->id}&station=cozinha")->json('data.items.0');
        $this->assertSame(['sem cebola', 5, ['Ao ponto', 'Bacon', 'Queijo']], [$kitchen['notes'], $kitchen['tab']['table_number'], array_column($kitchen['modifiers'], 'name')]);
        foreach (['preparing', 'ready', 'delivered'] as $status) {
            $this->postJson("/api/v1/food/kitchen/{$kitchen['id']}/advance")->assertOk()->assertJsonPath('data.status', $status);
        }
        $this->postJson("/api/v1/food/kitchen/{$kitchen['id']}/advance")->assertStatus(422);

        // Fechamento: venda do PDV com a taxa de serviço por fora da nota.
        $cash = PaymentMethod::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('type', 'cash')->sole();
        $this->postJson("/api/v1/food/tabs/{$tab['id']}/close", ['cash_session_id' => $this->session, 'document' => 'none',
            'payments' => [['payment_method_id' => $cash->id, 'amount_cents' => 110_00]]])->assertStatus(422); // faltou a taxa
        $closed = $this->postJson("/api/v1/food/tabs/{$tab['id']}/close", ['cash_session_id' => $this->session, 'document' => 'none',
            'payments' => [['payment_method_id' => $cash->id, 'amount_cents' => 130_00]]])->assertCreated()->json('data');
        $this->assertSame(9_00, $closed['change_cents']);
        $order = SalesOrder::withoutGlobalScopes()->with('items')->findOrFail($closed['order_id']);
        $this->assertSame([110_00, 11_00, 'invoiced', 'pos'], [$order->total_cents, $order->service_fee_cents, $order->status, $order->channel]);
        $this->assertEqualsCanonicalizing([['Hambúrguer', 2.0, 37_00], ['Chopp', 3.0, 12_00]],
            $order->items->map(fn ($i) => [$i->description, (float) $i->quantity, $i->unit_price_cents])->all());
        $this->assertSame(121_00, (int) Title::withoutGlobalScopes()->where('document_id', $order->id)->sum('paid_cents'));
        $this->getJson("/api/v1/food/tabs/{$tab['id']}")->assertJsonPath('data.status', 'closed');
        $this->postJson("/api/v1/food/tabs/{$tab['id']}/items", ['items' => [['product_id' => $this->beer->id, 'quantity' => 1]]])->assertStatus(422);
    }

    public function test_cancelamento_de_item_enviado_exige_motivo_e_comanda_avulsa_sem_taxa(): void
    {
        $this->postJson('/api/v1/food/tabs', ['branch_id' => $this->branch->id])->assertStatus(422);
        $tab = $this->postJson('/api/v1/food/tabs', ['branch_id' => $this->branch->id, 'label' => 'Balcão — João'])->assertCreated()->json('data');
        $tab = $this->postJson("/api/v1/food/tabs/{$tab['id']}/items", ['send' => true, 'items' => [['product_id' => $this->beer->id, 'quantity' => 2]]])->json('data');
        $item = $tab['items'][0]['id'];
        $this->postJson("/api/v1/food/items/{$item}/cancel")->assertStatus(422)->assertJsonValidationErrors(['reason'], 'error.details');
        $this->postJson("/api/v1/food/tabs/{$tab['id']}/cancel", ['reason' => 'cliente foi embora'])->assertStatus(422);
        $this->postJson("/api/v1/food/items/{$item}/cancel", ['reason' => 'derramou'])->assertOk()->assertJsonPath('data.items.0.status', 'canceled');
        $this->getJson("/api/v1/food/tabs/{$tab['id']}/bill?with_service_fee=0")->assertOk()->assertJsonPath('data.total_cents', 0);
        $this->postJson("/api/v1/food/tabs/{$tab['id']}/cancel", ['reason' => 'cliente foi embora'])->assertOk()->assertJsonPath('data.status', 'canceled');
        $this->assertSame(0, collect($this->getJson("/api/v1/food/floor?branch_id={$this->branch->id}")->json('data.loose_tabs'))->count());
    }

    public function test_cardapio_busca_e_indica_opcoes(): void
    {
        $menu = $this->getJson('/api/v1/food/menu?q=hamb')->assertOk()->json('data');
        $this->assertSame([['Hambúrguer', 30_00, true, 'cozinha']], array_map(fn ($p) => [$p['name'], $p['price_cents'], $p['has_options'], $p['station']], $menu));
        $this->assertSame('bar', $this->getJson('/api/v1/food/menu?q=CHOPP')->json('data.0.station'));
    }

    public function test_transferir_de_mesa_e_sem_modulo_food_nao_acessa(): void
    {
        $tab = $this->openAtTable(1);
        $ten = collect($this->getJson("/api/v1/food/floor?branch_id={$this->branch->id}")->json('data.tables'))->firstWhere('number', 10);
        $this->postJson("/api/v1/food/tabs/{$tab['id']}/transfer", ['table_id' => $ten['id']])->assertOk()->assertJsonPath('data.table.number', 10);
        $floor = collect($this->getJson("/api/v1/food/floor?branch_id={$this->branch->id}")->json('data.tables'));
        $this->assertSame([0, 1], [count($floor->firstWhere('number', 1)['tabs']), count($floor->firstWhere('number', 10)['tabs'])]);

        $this->tenant->forceFill(['modules' => ['estoque', 'financeiro', 'pdv']])->save();
        $this->getJson("/api/v1/food/floor?branch_id={$this->branch->id}")->assertForbidden();
    }
}
