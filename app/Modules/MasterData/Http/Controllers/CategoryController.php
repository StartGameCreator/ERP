<?php

namespace App\Modules\MasterData\Http\Controllers;

use App\Modules\MasterData\Models\Category;
use App\Modules\MasterData\Models\Product;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** Categorias em até dois níveis (categoria → subcategoria). */
class CategoryController extends SupportTableController
{
    protected function model(): string
    {
        return Category::class;
    }

    protected function rules(?Model $record): array
    {
        $tenantId = app(TenantContext::class)->tenantId();

        return [
            'name' => ['required', 'string', 'max:80'],
            'parent_id' => ['nullable', 'uuid',
                // Pai precisa ser da empresa, de primeiro nível e diferente do próprio registro.
                Rule::exists('categories', 'id')->where('tenant_id', $tenantId)->whereNull('parent_id'),
                Rule::notIn(array_filter([$record?->getKey()]))],
            'active' => ['boolean'],
        ];
    }

    protected function present(Model $record): array
    {
        return $record->only(['id', 'name', 'parent_id', 'active']);
    }

    protected function inUse(Model $record): ?string
    {
        return match (true) {
            Product::withTrashed()->where('category_id', $record->getKey())->exists() => 'Categoria usada em produtos.',
            Category::query()->where('parent_id', $record->getKey())->exists() => 'Categoria tem subcategorias.',
            default => null,
        };
    }
}
