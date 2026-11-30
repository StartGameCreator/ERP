<?php

namespace App\Modules\Finance\Services;

use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\FinancialCategory;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Database\Eloquent\Model;

/** Plano de contas padrão e a conta "Caixa" de toda empresa. Idempotente. */
class FinanceDefaults
{
    /** system_key => [tipo, nome]; as chaves são usadas pela geração automática de títulos. */
    public const CATEGORIES = [
        'sales' => ['income', 'Vendas'],
        'services' => ['income', 'Serviços prestados'],
        'supplier_credit' => ['income', 'Créditos de fornecedores'],
        'other_income' => ['income', 'Outras receitas'],
        'purchases' => ['expense', 'Compras / Fornecedores'],
        'customer_refund' => ['expense', 'Devoluções a clientes'],
        'rent' => ['expense', 'Aluguel'],
        'payroll' => ['expense', 'Salários e encargos'],
        'taxes' => ['expense', 'Impostos e taxas'],
        'bank_fees' => ['expense', 'Tarifas bancárias'],
        'cash_difference' => ['expense', 'Diferença de caixa'],
        'other_expense' => ['expense', 'Outras despesas'],
    ];

    public function seed(Tenant $tenant): void
    {
        Model::withoutEvents(function () use ($tenant) {
            foreach (self::CATEGORIES as $key => [$type, $name]) {
                FinancialCategory::withoutGlobalScopes()->firstOrCreate(['tenant_id' => $tenant->id, 'system_key' => $key], ['type' => $type, 'name' => $name]);
            }
            if (! FinancialAccount::withoutGlobalScopes()->where('tenant_id', $tenant->id)->exists()) {
                FinancialAccount::withoutGlobalScopes()->create(['tenant_id' => $tenant->id, 'type' => 'cash', 'name' => 'Caixa', 'opening_date' => now()->toDateString()]);
            }
        });
    }

    public static function categoryId(string $tenantId, string $key): ?string
    {
        return FinancialCategory::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('system_key', $key)->value('id');
    }
}
