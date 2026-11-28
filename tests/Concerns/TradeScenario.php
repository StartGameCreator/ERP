<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\MasterData\Models\Person;
use App\Modules\MasterData\Models\Product;
use App\Modules\MasterData\Models\Unit;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Tenant;

/** Empresa com o módulo "estoque", duas filiais, cliente, fornecedor e produtos (UN e KG). */
trait TradeScenario
{
    use TenancyHelpers;

    protected Tenant $tenant;

    protected Branch $branch;

    protected Branch $branch2;

    protected Person $customer;

    protected Person $supplier;

    protected Product $pao;   // KG, 3 casas

    protected Product $bolo;  // UN, inteiro

    protected User $user;

    protected function setUpTrade(array $permissions = ['stock.view', 'stock.manage', 'sales.view', 'sales.manage', 'purchases.view', 'purchases.manage', 'settings.manage']): void
    {
        $this->tenant = Tenant::factory()->create(['modules' => ['estoque']]);
        $this->branch = Branch::factory()->for($this->tenant)->create(['name' => 'Matriz']);
        $this->branch2 = Branch::factory()->for($this->tenant)->create(['name' => 'Loja 2']);
        $this->customer = Person::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Ana Cliente', 'roles' => ['customer']]);
        $this->supplier = Person::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Moinho Fornecedor', 'roles' => ['supplier']]);
        $unit = fn (string $code) => Unit::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('code', $code)->value('id');
        $this->pao = Product::factory()->create(['tenant_id' => $this->tenant->id, 'code' => 'PAO', 'name' => 'Pão francês', 'unit_id' => $unit('KG'), 'price_cents' => 1590]);
        $this->bolo = Product::factory()->create(['tenant_id' => $this->tenant->id, 'code' => 'BOLO', 'name' => 'Bolo', 'unit_id' => $unit('UN'), 'price_cents' => 3000]);
        $this->user = $this->tenantUser($this->tenant, $permissions);
    }

    protected function stockOf(Product $product, ?Branch $branch = null): array
    {
        $b = StockBalance::withoutGlobalScopes()->where('product_id', $product->id)->where('branch_id', ($branch ?? $this->branch)->id)->first();

        return [(string) ($b->quantity ?? '0.000'), (string) ($b->reserved ?? '0.000')];
    }

    /** Dá entrada inicial por ajuste. */
    protected function putStock(Product $product, string $quantity, ?Branch $branch = null): void
    {
        $this->actingAs($this->user, 'sanctum')->postJson('/api/v1/stock/adjustments', [
            'branch_id' => ($branch ?? $this->branch)->id, 'product_id' => $product->id, 'direction' => 'in', 'quantity' => $quantity, 'notes' => 'Saldo inicial',
        ])->assertCreated();
    }
}
