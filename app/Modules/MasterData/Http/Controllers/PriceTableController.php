<?php

namespace App\Modules\MasterData\Http\Controllers;

use App\Modules\MasterData\Models\PriceTable;
use App\Modules\MasterData\Models\PriceTableItem;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Tabelas de preço (uma padrão por empresa) e os preços de cada item. */
class PriceTableController
{
    public function __construct(private TenantContext $context) {}

    public function index(): JsonResponse
    {
        $tables = PriceTable::query()->withCount('items')->orderByDesc('is_default')->orderBy('name')->get();

        return ApiResponse::success($tables->map(self::present(...))->all());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(null));
        $table = DB::transaction(function () use ($data) {
            $this->releaseDefault($data, null);

            return PriceTable::create($data);
        });

        return ApiResponse::success(self::present($table->loadCount('items')), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $table = PriceTable::findOrFail($id);
        $data = $request->validate($this->rules($table));
        if ($table->is_default && array_key_exists('is_default', $data) && ! $data['is_default']) {
            throw ValidationException::withMessages(['is_default' => 'Defina outra tabela como padrão antes.']);
        }
        DB::transaction(function () use ($table, $data) {
            $this->releaseDefault($data, $table);
            $table->update($data);
        });

        return ApiResponse::success(self::present($table->loadCount('items')));
    }

    public function destroy(string $id): JsonResponse
    {
        $table = PriceTable::findOrFail($id);
        if ($table->is_default) {
            throw ValidationException::withMessages(['is_default' => 'A tabela padrão não pode ser excluída.']);
        }
        $table->delete();

        return ApiResponse::success(null);
    }

    public function items(Request $request, string $id): JsonResponse
    {
        $table = PriceTable::findOrFail($id);
        $q = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);

        $page = PriceTableItem::query()->with('product:id,code,name,price_cents')
            ->where('price_table_id', $table->id)
            ->when($q['q'] ?? null, fn (Builder $query, string $term) => $query->whereHas('product', fn (Builder $p) => $p->where('name', 'ilike', '%'.addcslashes($term, '%_\\').'%')->orWhere('code', 'ilike', '%'.addcslashes($term, '%_\\').'%')))
            ->join('products', 'products.id', '=', 'price_table_items.product_id')->orderBy('products.name')->select('price_table_items.*')
            ->paginate($q['per_page'] ?? 50);

        return ApiResponse::paginated($page, $page->getCollection()->map(fn (PriceTableItem $i) => [
            'product_id' => $i->product_id,
            'code' => $i->product?->code,
            'name' => $i->product?->name,
            'base_price_cents' => $i->product?->price_cents,
            'price_cents' => $i->price_cents,
        ])->all());
    }

    /** Grava preços em lote (cria ou atualiza); price_cents null remove o item da tabela. */
    public function saveItems(Request $request, string $id): JsonResponse
    {
        $table = PriceTable::findOrFail($id);
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.product_id' => ['required', 'uuid', Rule::exists('products', 'id')->where('tenant_id', $this->context->tenantId())->whereNull('deleted_at')],
            'items.*.price_cents' => ['nullable', 'integer', 'min:0'],
        ]);

        DB::transaction(function () use ($table, $data) {
            foreach ($data['items'] as $item) {
                $item['price_cents'] === null
                    ? PriceTableItem::query()->where('price_table_id', $table->id)->where('product_id', $item['product_id'])->delete()
                    : PriceTableItem::query()->updateOrCreate(['price_table_id' => $table->id, 'product_id' => $item['product_id']], ['price_cents' => $item['price_cents']]);
            }
        });

        return ApiResponse::success(['saved' => count($data['items'])]);
    }

    /** @return array<string, array<int, mixed>> */
    private function rules(?PriceTable $table): array
    {
        return [
            'name' => ['required', 'string', 'max:60', Rule::unique('price_tables', 'name')->where('tenant_id', $this->context->tenantId())->ignore($table?->id)],
            'is_default' => ['boolean'],
            'valid_from' => ['nullable', 'date'],
            'valid_until' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'active' => ['boolean'],
        ];
    }

    /** Uma tabela padrão por empresa (índice único): desmarca a anterior ANTES de marcar a nova. */
    private function releaseDefault(array $data, ?PriceTable $table): void
    {
        if (! empty($data['is_default'])) {
            PriceTable::query()->when($table, fn ($q) => $q->whereKeyNot($table->id))->where('is_default', true)->update(['is_default' => false]);
        }
    }

    /** @return array<string,mixed> */
    public static function present(PriceTable $t): array
    {
        return [
            'id' => $t->id, 'name' => $t->name, 'is_default' => $t->is_default, 'active' => $t->active,
            'valid_from' => $t->valid_from?->toDateString(), 'valid_until' => $t->valid_until?->toDateString(),
            'items_count' => $t->items_count ?? 0,
        ];
    }
}
