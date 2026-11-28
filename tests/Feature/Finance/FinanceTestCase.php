<?php

namespace Tests\Feature\Finance;

use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\FinancialCategory;
use App\Modules\Finance\Models\Title;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\TradeScenario;
use Tests\TestCase;

/** Empresa com estoque + financeiro, conta bancária e caixa. */
abstract class FinanceTestCase extends TestCase
{
    use RefreshDatabase, TradeScenario;

    protected FinancialAccount $bank;

    protected FinancialAccount $cash;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTrade(['stock.view', 'stock.manage', 'sales.view', 'sales.manage', 'purchases.view', 'purchases.manage', 'finance.view', 'finance.manage', 'cash.operate', 'settings.manage']);
        $this->tenant->forceFill(['modules' => ['estoque', 'financeiro']])->save();
        $this->cash = FinancialAccount::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('type', 'cash')->sole();
        $this->bank = FinancialAccount::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'type' => 'bank', 'name' => 'Banco do Brasil', 'opening_date' => now()->toDateString()]);
        $this->actingAs($this->user, 'sanctum');
    }

    protected function category(string $key): string
    {
        return FinancialCategory::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('system_key', $key)->value('id');
    }

    protected function title(array $attrs = []): Title
    {
        return Title::withoutGlobalScopes()->create($attrs + [
            'tenant_id' => $this->tenant->id, 'kind' => 'receivable', 'number' => random_int(1000, 999999), 'description' => 'Serviço',
            'issue_date' => now()->toDateString(), 'due_date' => now()->toDateString(), 'amount_cents' => 10000, 'status' => 'open',
        ]);
    }

    protected function settle(Title $title, array $data): TestResponse
    {
        return $this->postJson("/api/v1/finance/titles/{$title->id}/settle", $data + ['account_id' => $this->bank->id, 'paid_at' => now()->toDateString()]);
    }

    protected function balance(FinancialAccount $account): int
    {
        return $account->fresh()->balance();
    }
}
