<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Services\Quantity;
use App\Modules\Inventory\Services\StockService;
use App\Modules\MasterData\Models\Product;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Support\TenantContext;
use App\Modules\Trade\Support\TradeRules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Estoque por filial: saldos, histórico de movimentos, ajustes, inventário e transferências. */
class StockController
{
    public function __construct(private StockService $stock, private TenantContext $context) {}

    public function balances(Request $request): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => ['nullable', 'uuid'],
            'q' => ['nullable', 'string', 'max:100'],
            'only_negative' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = StockBalance::query()->with(['product:id,code,name,unit_id,cost_cents', 'product.unit:id,code', 'branch:id,name'])
            ->join('products', 'products.id', '=', 'stock_balances.product_id')->whereNull('products.deleted_at')
            ->when($data['branch_id'] ?? null, fn (Builder $q, string $b) => $q->where('stock_balances.branch_id', $b))
            ->when($data['q'] ?? null, fn (Builder $q, string $t) => $q->where(fn (Builder $w) => $w->where('products.name', 'ilike', '%'.addcslashes($t, '%_\\').'%')->orWhere('products.code', 'ilike', '%'.addcslashes($t, '%_\\').'%')))
            ->when($data['only_negative'] ?? false, fn (Builder $q) => $q->where('stock_balances.quantity', '<', 0))
            ->orderBy('products.name')->select('stock_balances.*')
            ->paginate($data['per_page'] ?? 50);

        return ApiResponse::paginated($page, $page->getCollection()->map(fn (StockBalance $b) => [
            'branch' => ['id' => $b->branch_id, 'name' => $b->branch?->name],
            'product' => ['id' => $b->product_id, 'code' => $b->product?->code, 'name' => $b->product?->name, 'unit' => $b->product?->unit?->code],
            'quantity' => (string) $b->quantity, 'reserved' => (string) $b->reserved, 'available' => $b->available(),
            'cost_cents' => $b->product?->cost_cents,
        ])->all());
    }

    public function movements(Request $request): JsonResponse
    {
        $data = $request->validate([
            'product_id' => ['nullable', 'uuid'],
            'branch_id' => ['nullable', 'uuid'],
            'reason' => ['nullable', Rule::in(array_keys(StockMovement::REASONS))],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = StockMovement::query()->with(['product:id,code,name', 'branch:id,name'])
            ->when($data['product_id'] ?? null, fn (Builder $q, string $v) => $q->where('product_id', $v))
            ->when($data['branch_id'] ?? null, fn (Builder $q, string $v) => $q->where('branch_id', $v))
            ->when($data['reason'] ?? null, fn (Builder $q, string $v) => $q->where('reason', $v))
            ->when($data['from'] ?? null, fn (Builder $q, string $v) => $q->where('created_at', '>=', $v))
            ->when($data['to'] ?? null, fn (Builder $q, string $v) => $q->where('created_at', '<', now()->parse($v)->addDay()))
            ->orderByDesc('seq')
            ->paginate($data['per_page'] ?? 50);

        return ApiResponse::paginated($page, $page->getCollection()->map(fn (StockMovement $m) => [
            'id' => $m->id, 'created_at' => $m->created_at?->toIso8601String(),
            'branch' => ['id' => $m->branch_id, 'name' => $m->branch?->name],
            'product' => ['id' => $m->product_id, 'code' => $m->product?->code, 'name' => $m->product?->name],
            'direction' => $m->direction, 'reason' => $m->reason, 'reason_label' => StockMovement::REASONS[$m->reason] ?? $m->reason,
            'quantity' => (string) $m->quantity, 'balance_after' => (string) $m->balance_after, 'notes' => $m->notes,
        ])->all());
    }

    /** Ajuste manual (entrada ou saída) com motivo obrigatório. */
    public function adjust(Request $request): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => ['required', 'uuid', TradeRules::own('branches')],
            'product_id' => ['required', 'uuid', TradeRules::own('products')],
            'direction' => ['required', Rule::in(['in', 'out'])],
            'quantity' => ['required'],
            'notes' => ['required', 'string', 'max:255'],
        ]);
        $product = $this->stockedProduct($data['product_id']);
        $quantity = Quantity::of($data['quantity'], (int) $product->unit->decimals);

        $movement = DB::transaction(fn () => $this->stock->move($product, $data['branch_id'], $data['direction'], 'adjustment', $quantity, $product->cost_cents, null, $data['notes']));

        return ApiResponse::success(['balance_after' => (string) $movement?->balance_after], 201);
    }

    /** Inventário: informa a quantidade contada de cada item; o sistema lança as diferenças. */
    public function count(Request $request): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => ['required', 'uuid', TradeRules::own('branches')],
            'notes' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:1000'],
            'items.*.product_id' => ['required', 'uuid', TradeRules::own('products')],
            'items.*.counted' => ['required'],
        ]);

        $adjusted = DB::transaction(function () use ($data) {
            $count = 0;
            foreach ($data['items'] as $i => $item) {
                $product = $this->stockedProduct($item['product_id']);
                $counted = Quantity::of($item['counted'], (int) $product->unit->decimals, "items.{$i}.counted");
                $count += $this->stock->count($product, $data['branch_id'], $counted, $data['notes'] ?? null) ? 1 : 0;
            }

            return $count;
        });

        return ApiResponse::success(['adjusted' => $adjusted]);
    }

    public function transfer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from_branch_id' => ['required', 'uuid', TradeRules::own('branches')],
            'to_branch_id' => ['required', 'uuid', 'different:from_branch_id', TradeRules::own('branches')],
            'notes' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:300'],
            'items.*.product_id' => ['required', 'uuid', TradeRules::own('products')],
            'items.*.quantity' => ['required'],
        ]);

        DB::transaction(function () use ($data) {
            foreach ($data['items'] as $i => $item) {
                $product = $this->stockedProduct($item['product_id']);
                $quantity = Quantity::of($item['quantity'], (int) $product->unit->decimals, "items.{$i}.quantity");
                $this->stock->transfer($product, $data['from_branch_id'], $data['to_branch_id'], $quantity, $data['notes'] ?? null);
            }
        });

        return ApiResponse::success(['transferred' => count($data['items'])]);
    }

    public function settings(): JsonResponse
    {
        return ApiResponse::success(['allow_negative_stock' => (bool) $this->context->tenant()?->allow_negative_stock]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate(['allow_negative_stock' => ['required', 'boolean']]);
        $this->context->tenant()->forceFill($data)->save();

        return ApiResponse::success($data);
    }

    private function stockedProduct(string $id): Product
    {
        $product = Product::query()->with('unit')->findOrFail($id);
        if ($product->type !== 'product') {
            throw ValidationException::withMessages(['product_id' => 'Serviços não têm estoque.']);
        }

        return $product;
    }
}
