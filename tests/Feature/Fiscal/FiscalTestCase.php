<?php

namespace Tests\Feature\Fiscal;

use App\Modules\Fiscal\Models\FiscalOperation;
use App\Modules\Fiscal\Models\FiscalRule;
use App\Modules\Fiscal\Services\FiscalProfileService;
use App\Modules\Fiscal\Services\PlatformRulesSeeder;
use App\Modules\Fiscal\Services\ReferenceSeeder;
use App\Modules\MasterData\Models\Person;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\TradeScenario;
use Tests\TestCase;

/**
 * Empresa com o módulo "fiscal", matriz em Goiás (GO), filial 2 no DF, tabelas oficiais e regras-base semeadas.
 * Clientes: contribuinte em GO e consumidor final (não contribuinte) no DF.
 */
abstract class FiscalTestCase extends TestCase
{
    use RefreshDatabase, TradeScenario;

    protected Person $contributorGo;

    protected Person $consumerDf;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTrade(['fiscal.view', 'fiscal.manage', 'products.view']);
        $this->tenant->forceFill(['modules' => ['estoque', 'fiscal']])->save();
        app(ReferenceSeeder::class)->run();
        app(PlatformRulesSeeder::class)->run();
        $this->branch->forceFill(['uf' => 'GO'])->save();
        $this->branch2->forceFill(['uf' => 'DF'])->save();
        $this->contributorGo = Person::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Mercado Goiano', 'roles' => ['customer'], 'state' => 'GO', 'ie_indicator' => 1, 'state_registration' => '109876547']);
        $this->consumerDf = Person::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Consumidora DF', 'roles' => ['customer'], 'state' => 'DF', 'ie_indicator' => 9]);
        $this->pao->forceFill(['ncm' => '19059090', 'origin' => 0, 'sped_item_type' => '00'])->save();
        $this->travelTo('2026-11-28 10:00:00');
        $this->actingAs($this->user, 'sanctum');
    }

    protected function regime(string $regime, array $extra = []): void
    {
        app(FiscalProfileService::class)->define($this->tenant->id, $extra + ['regime' => $regime, 'valid_from' => '2026-01-01']);
    }

    protected function operation(string $kind): FiscalOperation
    {
        return FiscalOperation::withoutGlobalScopes()->whereNull('tenant_id')->where('kind', $kind)->sole();
    }

    /** @param  array<string, mixed>  $data */
    protected function simulate(string $kind, array $data = []): TestResponse
    {
        return $this->postJson('/api/v1/fiscal/simulate', $data + [
            'operation_id' => $this->operation($kind)->id, 'branch_id' => $this->branch->id, 'product_id' => $this->pao->id,
        ]);
    }

    /** Regra da empresa criada direto no banco (os testes de API cobrem a criação pela API). */
    protected function companyRule(string $tax, array $attributes): FiscalRule
    {
        return FiscalRule::withoutGlobalScopes()->create($attributes + [
            'tenant_id' => $this->tenant->id, 'tax' => $tax, 'name' => "Regra {$tax}", 'valid_from' => '2024-01-01', 'validated' => true,
        ]);
    }
}
