<?php

namespace Tests\Feature\Trade;

use App\Modules\Inventory\Models\StockMovement;
use App\Modules\MasterData\Models\Product;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\TradeScenario;
use Tests\TestCase;

class StockTest extends TestCase
{
    use RefreshDatabase, TradeScenario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTrade();
    }

    public function test_ajuste_de_entrada_e_saida_atualiza_saldo_e_historico(): void
    {
        $this->putStock($this->pao, '10.5');
        $this->postJson('/api/v1/stock/adjustments', ['branch_id' => $this->branch->id, 'product_id' => $this->pao->id, 'direction' => 'out', 'quantity' => '0,25', 'notes' => 'Quebra'])
            ->assertCreated()->assertJsonPath('data.balance_after', '10.250');

        $this->assertSame(['10.250', '0.000'], $this->stockOf($this->pao));
        $this->getJson("/api/v1/stock/movements?product_id={$this->pao->id}")->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.reason_label', 'Ajuste manual')
            ->assertJsonPath('data.0.balance_after', '10.250');
    }

    public function test_saida_sem_saldo_e_bloqueada_por_padrao(): void
    {
        $this->putStock($this->bolo, '2');

        $this->postJson('/api/v1/stock/adjustments', ['branch_id' => $this->branch->id, 'product_id' => $this->bolo->id, 'direction' => 'out', 'quantity' => '3', 'notes' => 'x'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INSUFFICIENT_STOCK')
            ->assertJsonPath('error.message', 'Saldo insuficiente de "Bolo": disponível 2, necessário 3.');
        $this->assertSame('2.000', $this->stockOf($this->bolo)[0]);
    }

    public function test_empresa_que_permite_negativo_aceita_a_saida(): void
    {
        $this->actingAs($this->user, 'sanctum')->putJson('/api/v1/stock/settings', ['allow_negative_stock' => true])->assertOk();

        $this->postJson('/api/v1/stock/adjustments', ['branch_id' => $this->branch->id, 'product_id' => $this->bolo->id, 'direction' => 'out', 'quantity' => '3', 'notes' => 'x'])
            ->assertCreated()->assertJsonPath('data.balance_after', '-3.000');
    }

    public function test_quantidade_respeita_as_casas_decimais_da_unidade(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/stock/adjustments', ['branch_id' => $this->branch->id, 'product_id' => $this->bolo->id, 'direction' => 'in', 'quantity' => '1.5', 'notes' => 'x'])
            ->assertStatus(422)->assertJsonValidationErrors(['quantity' => 'Esta unidade só aceita quantidades inteiras.'], 'error.details');
        $this->postJson('/api/v1/stock/adjustments', ['branch_id' => $this->branch->id, 'product_id' => $this->pao->id, 'direction' => 'in', 'quantity' => '1.2345', 'notes' => 'x'])
            ->assertStatus(422)->assertJsonValidationErrors(['quantity' => 'Esta unidade aceita até 3 casa(s) decimal(is).'], 'error.details');
    }

    public function test_inventario_lanca_so_as_diferencas(): void
    {
        $this->putStock($this->pao, '10');
        $this->putStock($this->bolo, '5');

        $this->postJson('/api/v1/stock/counts', ['branch_id' => $this->branch->id, 'items' => [
            ['product_id' => $this->pao->id, 'counted' => '8.4'],
            ['product_id' => $this->bolo->id, 'counted' => '5'],
        ]])->assertOk()->assertJsonPath('data.adjusted', 1);

        $this->assertSame('8.400', $this->stockOf($this->pao)[0]);
        $this->assertSame(1, StockMovement::withoutGlobalScopes()->where('reason', 'inventory_count')->count());
    }

    public function test_transferencia_entre_filiais(): void
    {
        $this->putStock($this->bolo, '10');

        $this->postJson('/api/v1/stock/transfers', ['from_branch_id' => $this->branch->id, 'to_branch_id' => $this->branch2->id, 'items' => [['product_id' => $this->bolo->id, 'quantity' => '4']]])
            ->assertOk();

        $this->assertSame('6.000', $this->stockOf($this->bolo)[0]);
        $this->assertSame('4.000', $this->stockOf($this->bolo, $this->branch2)[0]);
    }

    public function test_nao_movimenta_estoque_em_filial_de_outra_empresa(): void
    {
        $foreign = Branch::factory()->for(Tenant::factory()->create())->create();

        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/stock/adjustments', ['branch_id' => $foreign->id, 'product_id' => $this->bolo->id, 'direction' => 'in', 'quantity' => '1', 'notes' => 'x'])
            ->assertStatus(422)->assertJsonValidationErrors(['branch_id'], 'error.details');
    }

    public function test_servico_nao_tem_estoque(): void
    {
        $service = Product::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'service', 'code' => 'SRV']);

        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/stock/adjustments', ['branch_id' => $this->branch->id, 'product_id' => $service->id, 'direction' => 'in', 'quantity' => '1', 'notes' => 'x'])
            ->assertStatus(422)->assertJsonValidationErrors(['product_id' => 'Serviços não têm estoque.'], 'error.details');
    }

    public function test_movimento_de_estoque_nao_pode_ser_alterado_nem_apagado(): void
    {
        $this->putStock($this->bolo, '1');

        $this->expectException(QueryException::class);
        StockMovement::withoutGlobalScopes()->first()->delete();
    }

    public function test_sem_o_modulo_estoque_no_plano_responde_403(): void
    {
        $this->tenant->forceFill(['modules' => []])->save();

        $this->actingAs($this->user, 'sanctum')->getJson('/api/v1/stock/balances')->assertStatus(403);
    }
}
