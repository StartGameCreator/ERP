<?php

namespace Tests\Feature\Pos;

use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\MasterData\Models\PaymentMethod;
use App\Modules\Trade\Models\SalesOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\TradeScenario;
use Tests\TestCase;

/** SEUPDV (18): catálogo para o caixa off-line e sincronização idempotente das vendas feitas sem internet. */
class PosOfflineSyncTest extends TestCase
{
    use RefreshDatabase, TradeScenario;

    private string $session;

    private string $cash;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTrade(['pos.sell', 'cash.operate', 'stock.view', 'stock.manage', 'finance.view']);
        $this->tenant->forceFill(['modules' => ['estoque', 'financeiro', 'pdv']])->save();
        $this->actingAs($this->user, 'sanctum');
        $this->putStock($this->bolo, '5');
        $account = FinancialAccount::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('type', 'cash')->sole();
        $this->session = $this->postJson('/api/v1/finance/cash-sessions', ['account_id' => $account->id])->assertCreated()->json('data.id');
        $this->cash = PaymentMethod::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('type', 'cash')->sole()->id;
    }

    private function sale(string $ref, string $quantity, int $paid): array
    {
        return ['client_ref' => $ref, 'sold_at' => now()->subHour()->toIso8601String(), 'branch_id' => $this->branch->id, 'cash_session_id' => $this->session,
            'items' => [['product_id' => $this->bolo->id, 'quantity' => $quantity]], 'payments' => [['payment_method_id' => $this->cash, 'amount_cents' => $paid]]];
    }

    public function test_catalogo_traz_produtos_com_preco_e_codigo(): void
    {
        $catalog = $this->getJson('/api/v1/pos/catalog')->assertOk()->json('data');
        $bolo = collect($catalog['products'])->firstWhere('code', 'BOLO');
        $this->assertSame([30_00, 'UN', 0], [$bolo['unit_price_cents'], $bolo['unit'], $bolo['decimals']]);
        $this->assertSame('KG', collect($catalog['products'])->firstWhere('code', 'PAO')['unit']);
    }

    public function test_sincroniza_cada_venda_uma_vez_e_recusa_a_invalida_sem_travar_as_outras(): void
    {
        $a = (string) Str::uuid();
        $b = (string) Str::uuid();
        $c = (string) Str::uuid();
        $results = $this->postJson('/api/v1/pos/sync', ['sales' => [
            $this->sale($a, '2', 60_00),
            $this->sale($b, '1', 10_00),      // pagamento menor que o total
            $this->sale($c, '1', 50_00),      // troco de R$ 20
        ]])->assertOk()->json('data.results');
        $this->assertSame(['created', 'rejected', 'created'], array_column($results, 'status'));
        $this->assertNotEmpty($results[1]['error']);

        // Reenvio (a resposta se perdeu): nada duplica.
        $again = $this->postJson('/api/v1/pos/sync', ['sales' => [$this->sale($a, '2', 60_00)]])->json('data.results.0');
        $this->assertSame(['duplicate', $results[0]['order_id']], [$again['status'], $again['order_id']]);
        $this->assertSame(2, SalesOrder::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->whereNotNull('client_ref')->count());
        $this->assertNotNull(SalesOrder::withoutGlobalScopes()->where('client_ref', $a)->value('offline_sold_at'));
        $this->assertSame('2.000', $this->stockOf($this->bolo)[0]); // 5 − 2 − 1

        // Estoque acabou entre a venda off-line e a sincronização: recusada com o motivo.
        $short = $this->postJson('/api/v1/pos/sync', ['sales' => [$this->sale((string) Str::uuid(), '9', 270_00)]])->json('data.results.0');
        $this->assertSame('rejected', $short['status']);
        $this->assertStringContainsString('Saldo insuficiente', $short['error']);

        // A venda on-line também aceita o código (idempotente).
        $ref = (string) Str::uuid();
        $first = $this->postJson('/api/v1/pos/sales', $this->sale($ref, '1', 30_00) + ['document' => 'none'])->assertCreated()->json('data.id');
        $this->assertSame($first, $this->postJson('/api/v1/pos/sales', $this->sale($ref, '1', 30_00) + ['document' => 'none'])->assertCreated()->json('data.id'));
    }
}
