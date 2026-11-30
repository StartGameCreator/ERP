<?php

namespace Tests\Feature\Agro;

use App\Modules\MasterData\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\TradeScenario;
use Tests\TestCase;

/**
 * Agro (15): fazenda com talhões T1 (100 ha) e T2 (50 ha); safra de soja (meta 60 sc/ha).
 * Insumos: adubo R$ 3,00/kg (5.000 kg em estoque) e herbicida R$ 40,00/L (100 L).
 */
class AgroTest extends TestCase
{
    use RefreshDatabase, TradeScenario;

    private Product $soy;

    private Product $fertilizer;

    private Product $herbicide;

    private array $farm;

    private array $season;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2027-02-15 12:00'));
        $this->setUpTrade(['agro.manage', 'stock.view', 'stock.manage']);
        $this->tenant->forceFill(['modules' => ['estoque', 'agro']])->save();
        $this->actingAs($this->user, 'sanctum');
        $this->soy = Product::factory()->create(['tenant_id' => $this->tenant->id, 'code' => 'SOJA', 'name' => 'Soja em grão (saca 60 kg)', 'unit_id' => $this->bolo->unit_id, 'price_cents' => 130_00]);
        $this->fertilizer = Product::factory()->create(['tenant_id' => $this->tenant->id, 'code' => 'NPK', 'name' => 'Adubo NPK', 'unit_id' => $this->pao->unit_id, 'cost_cents' => 3_00]);
        $this->herbicide = Product::factory()->create(['tenant_id' => $this->tenant->id, 'code' => 'HERB', 'name' => 'Herbicida', 'unit_id' => $this->bolo->unit_id, 'cost_cents' => 40_00]);
        $this->putStock($this->fertilizer, '5000');
        $this->putStock($this->herbicide, '100');

        $farm = $this->postJson('/api/v1/agro/farms', ['branch_id' => $this->branch->id, 'name' => 'Fazenda Boa Vista', 'area_ha' => 500, 'uf' => 'GO'])->assertCreated()->json('data');
        $this->postJson("/api/v1/agro/farms/{$farm['id']}/fields", ['name' => 'T1', 'area_ha' => 100])->assertCreated();
        $this->farm = $this->postJson("/api/v1/agro/farms/{$farm['id']}/fields", ['name' => 'T2', 'area_ha' => 50])->assertCreated()->json('data');
        $this->postJson("/api/v1/agro/farms/{$farm['id']}/fields", ['name' => 'T2', 'area_ha' => 10])->assertStatus(422);
        $this->season = $this->postJson('/api/v1/agro/seasons', ['farm_id' => $farm['id'], 'product_id' => $this->soy->id, 'name' => 'Soja 2026/27', 'crop' => 'soja',
            'starts_on' => '2026-10-01', 'target_yield' => 60])->assertCreated()->json('data');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function field(string $name): string
    {
        return collect($this->farm['fields'])->firstWhere('name', $name)['id'];
    }

    private function planting(array $season, string $field): string
    {
        return collect($season['plantings'])->firstWhere('field', $field)['id'];
    }

    public function test_caderno_de_campo_baixa_insumos_respeita_carencia_e_colheita_entra_no_estoque(): void
    {
        $url = "/api/v1/agro/seasons/{$this->season['id']}/plantings";
        $this->postJson($url, ['field_id' => $this->field('T1'), 'area_ha' => 120])->assertStatus(422)->assertJsonValidationErrors(['area_ha'], 'error.details');
        $this->postJson($url, ['field_id' => $this->field('T1'), 'area_ha' => 100, 'variety' => 'BRS 1010', 'planted_on' => '2026-10-10'])->assertCreated();
        $season = $this->postJson($url, ['field_id' => $this->field('T2'), 'area_ha' => 50])->assertCreated()->json('data');
        $this->postJson($url, ['field_id' => $this->field('T2'), 'area_ha' => 10])->assertStatus(422);
        $t1 = $this->planting($season, 'T1');
        $ops = "/api/v1/agro/plantings/{$t1}/operations";

        $this->postJson($ops, ['kind' => 'fertilizing', 'performed_on' => '2026-10-05', 'inputs' => [['product_id' => $this->fertilizer->id, 'quantity' => 9000]]])->assertStatus(422);
        $this->postJson($ops, ['kind' => 'fertilizing', 'performed_on' => '2026-10-05', 'service_cost_cents' => 1000_00,
            'inputs' => [['product_id' => $this->fertilizer->id, 'quantity' => 2000]]])->assertCreated();
        $this->postJson($ops, ['kind' => 'spraying', 'performed_on' => '2026-11-20', 'inputs' => [['product_id' => $this->herbicide->id, 'quantity' => 50]]])
            ->assertStatus(422)->assertJsonValidationErrors(['safety_interval_days'], 'error.details');
        $season = $this->postJson($ops, ['kind' => 'spraying', 'performed_on' => '2026-11-20', 'safety_interval_days' => 30, 'service_cost_cents' => 500_00, 'agronomist' => 'Eng. Agr. Lúcia (CREA 123)',
            'inputs' => [['product_id' => $this->herbicide->id, 'quantity' => 50]]])->assertCreated()->json('data');
        $this->assertSame('2026-12-20', collect($season['operations'])->firstWhere('kind', 'spraying')['safe_from']);
        $this->assertSame(['3000.000', '50.000'], [$this->stockOf($this->fertilizer)[0], $this->stockOf($this->herbicide)[0]]);

        // Colher dentro da carência exige justificativa.
        $this->postJson($ops, ['kind' => 'harvest', 'performed_on' => '2026-12-15', 'harvested_quantity' => 100])->assertStatus(422)->assertJsonValidationErrors(['performed_on'], 'error.details');
        $this->postJson($ops, ['kind' => 'harvest', 'performed_on' => '2027-02-01', 'harvested_quantity' => 6000, 'service_cost_cents' => 0])->assertCreated();
        $this->assertSame('6000.000', $this->stockOf($this->soy)[0]);

        $summary = $this->getJson("/api/v1/agro/seasons/{$this->season['id']}")->assertOk()->json('data.summary');
        // Insumos 6.000 + 2.000; serviços 1.000 + 500 → 9.500 em 150 ha; 6.000 sc → 1,58/sc; T1: 60 sc/ha.
        $this->assertSame([800000, 150000, 950000, 6333, '6000.000', 158], [$summary['inputs_cost_cents'], $summary['services_cost_cents'], $summary['total_cost_cents'],
            $summary['cost_per_ha_cents'], $summary['harvested_quantity'], $summary['cost_per_unit_cents']]);
        $this->assertSame('60.00', collect($summary['plantings'])->firstWhere('field', 'T1')['yield_per_ha']);
        $this->assertSame('40.00', $summary['yield_per_ha']);

        // Estorno da pulverização: o herbicida volta e sai do custo.
        $spraying = collect($this->getJson("/api/v1/agro/seasons/{$this->season['id']}")->json('data.operations'))->firstWhere('kind', 'spraying')['id'];
        $this->postJson("/api/v1/agro/operations/{$spraying}/cancel", ['reason' => 'Lançado no talhão errado'])->assertOk()->assertJsonPath('data.summary.inputs_cost_cents', 600000);
        $this->assertSame('100.000', $this->stockOf($this->herbicide)[0]);
        $this->postJson("/api/v1/agro/operations/{$spraying}/cancel", ['reason' => 'de novo'])->assertStatus(422);
    }

    public function test_colheita_na_carencia_com_justificativa_e_safra_encerrada_nao_aceita_lancamento(): void
    {
        $season = $this->postJson("/api/v1/agro/seasons/{$this->season['id']}/plantings", ['field_id' => $this->field('T1'), 'area_ha' => 100])->json('data');
        $ops = '/api/v1/agro/plantings/'.$this->planting($season, 'T1').'/operations';
        $this->postJson($ops, ['kind' => 'spraying', 'performed_on' => '2027-02-10', 'safety_interval_days' => 15, 'inputs' => [['product_id' => $this->herbicide->id, 'quantity' => 10]]])->assertCreated();
        $harvest = $this->postJson($ops, ['kind' => 'harvest', 'performed_on' => '2027-02-15', 'harvested_quantity' => 50, 'override_reason' => 'Produto com carência zero para soja (bula)'])
            ->assertCreated()->json('data.operations');
        $this->assertStringContainsString('Colheita dentro da carência', collect($harvest)->firstWhere('kind', 'harvest')['notes']);

        $this->patchJson("/api/v1/agro/seasons/{$this->season['id']}", ['status' => 'closed'])->assertOk();
        $this->postJson($ops, ['kind' => 'other', 'performed_on' => '2027-02-15'])->assertStatus(422)->assertJsonValidationErrors(['season'], 'error.details');
        $this->assertSame([['Soja 2026/27', 'closed', '50.000']], array_map(fn ($s) => [$s['name'], $s['status'], $s['summary']['harvested_quantity']], $this->getJson('/api/v1/agro/seasons')->json('data')));
    }

    public function test_sem_modulo_agro_nao_acessa(): void
    {
        $this->tenant->forceFill(['modules' => ['estoque']])->save();
        $this->getJson('/api/v1/agro/farms')->assertForbidden();
    }
}
