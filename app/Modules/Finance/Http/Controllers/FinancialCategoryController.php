<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Modules\Finance\Models\FinancialCategory;
use App\Modules\Finance\Models\FinancialEntry;
use App\Modules\Finance\Models\Title;
use App\Modules\MasterData\Http\Controllers\SupportTableController;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** Plano de contas: receitas e despesas em até dois níveis. Categorias do sistema não mudam de tipo. */
class FinancialCategoryController extends SupportTableController
{
    protected function model(): string
    {
        return FinancialCategory::class;
    }

    protected function rules(?Model $record): array
    {
        $tenantId = app(TenantContext::class)->tenantId();

        return [
            // Categoria do sistema não muda de tipo (a geração automática depende dele).
            'type' => ['required', Rule::in($record?->getAttribute('system_key') ? [$record->getAttribute('type')] : ['income', 'expense'])],
            'name' => ['required', 'string', 'max:80'],
            'parent_id' => ['nullable', 'uuid', Rule::exists('financial_categories', 'id')->where('tenant_id', $tenantId)->whereNull('parent_id'), Rule::notIn(array_filter([$record?->getKey()]))],
            'active' => ['boolean'],
        ];
    }

    protected function present(Model $record): array
    {
        return $record->only(['id', 'type', 'name', 'parent_id', 'system_key', 'active']);
    }

    protected function inUse(Model $record): ?string
    {
        return match (true) {
            $record->getAttribute('system_key') !== null => 'Categoria usada pela geração automática.',
            Title::query()->where('category_id', $record->getKey())->exists(), FinancialEntry::query()->where('category_id', $record->getKey())->exists() => 'Categoria com lançamentos.',
            default => null,
        };
    }
}
