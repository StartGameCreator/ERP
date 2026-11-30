<?php

namespace App\Modules\MasterData\Http\Controllers;

use App\Modules\MasterData\Models\PriceTable;
use App\Modules\MasterData\Models\Product;
use App\Modules\MasterData\Services\PriceResolver;
use App\Modules\MasterData\Support\ProductRules;
use App\Modules\Shared\Support\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Produtos e serviços da empresa. */
class ProductController
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::in(['product', 'service'])],
            'category_id' => ['nullable', 'uuid'],
            'active' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = Product::query()->with(['unit:id,code', 'category:id,name'])
            ->when($data['q'] ?? null, function (Builder $query, string $term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $query->where(fn (Builder $q) => $q->where('name', 'ilike', $like)->orWhere('code', 'ilike', $like)->orWhere('barcode', $term));
            })
            ->when($data['type'] ?? null, fn (Builder $q, string $type) => $q->where('type', $type))
            ->when($data['category_id'] ?? null, fn (Builder $q, string $id) => $q->where('category_id', $id))
            ->when(isset($data['active']), fn (Builder $q) => $q->where('active', (bool) $data['active']))
            ->orderBy('name')
            ->paginate($data['per_page'] ?? 25);

        return ApiResponse::paginated($page, $page->getCollection()->map(self::present(...))->all());
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success(self::present(Product::with(['unit', 'category'])->findOrFail($id)));
    }

    public function store(Request $request): JsonResponse
    {
        $request->replace(ProductRules::normalize($request->all()));
        $product = Product::create($request->validate(ProductRules::rules()));

        return ApiResponse::success(self::present($product->load(['unit', 'category'])), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $product = Product::findOrFail($id);
        $request->replace(ProductRules::normalize($request->all() + $product->only(['type', 'code', 'name', 'unit_id', 'price_cents'])));
        $product->update($request->validate(ProductRules::rules($product)));

        return ApiResponse::success(self::present($product->load(['unit', 'category'])));
    }

    public function destroy(string $id): JsonResponse
    {
        Product::findOrFail($id)->delete();

        return ApiResponse::success(null);
    }

    /** Preço de venda vigente (tabela informada, tabela padrão ou preço base). */
    public function price(Request $request, PriceResolver $prices, string $id): JsonResponse
    {
        $product = Product::findOrFail($id);
        $tableId = $request->validate(['price_table_id' => ['nullable', 'uuid']])['price_table_id'] ?? null;
        $table = $tableId ? PriceTable::findOrFail($tableId) : null;

        return ApiResponse::success($prices->priceFor($product, $table));
    }

    /** @return array<string,mixed> */
    public static function present(Product $p): array
    {
        return $p->only(['id', 'type', 'code', 'name', 'description', 'unit_id', 'category_id', 'barcode', 'ncm', 'cest', 'origin', 'ex_tipi', 'sped_item_type', 'class_trib', 'cost_cents', 'price_cents', 'active',
            'service_code', 'national_tax_code', 'nbs', 'federal_retentions', 'kitchen_station'])
            + ['unit_code' => $p->unit?->code, 'category_name' => $p->category?->name];
    }
}
