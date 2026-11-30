<?php

namespace App\Modules\MasterData\Http\Controllers;

use App\Modules\MasterData\Models\Product;
use App\Modules\MasterData\Models\Unit;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

class UnitController extends SupportTableController
{
    protected function model(): string
    {
        return Unit::class;
    }

    protected function orderBy(): string
    {
        return 'code';
    }

    protected function rules(?Model $record): array
    {
        return [
            'code' => ['required', 'string', 'max:10', 'regex:/^[A-Z0-9]+$/',
                Rule::unique('units', 'code')->where('tenant_id', app(TenantContext::class)->tenantId())->ignore($record?->getKey())],
            'name' => ['required', 'string', 'max:60'],
            'decimals' => ['required', 'integer', 'between:0,4'],
            'active' => ['boolean'],
        ];
    }

    protected function present(Model $record): array
    {
        return $record->only(['id', 'code', 'name', 'decimals', 'active']);
    }

    protected function inUse(Model $record): ?string
    {
        return Product::withTrashed()->where('unit_id', $record->getKey())->exists() ? 'Unidade usada em produtos.' : null;
    }
}
