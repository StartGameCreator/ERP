<?php

namespace App\Modules\Food\Http\Controllers;

use App\Modules\Food\Models\FoodTab;
use App\Modules\Food\Models\FoodTabItem;
use App\Modules\Food\Models\FoodTable;
use App\Modules\Food\Models\ModifierGroup;
use App\Modules\Food\Services\FoodService;
use App\Modules\MasterData\Models\Product;
use App\Modules\MasterData\Services\PriceResolver;
use App\Modules\Pos\Http\Controllers\PosController;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Salão: mesas e comandas abertas, lançar itens, mandar para a produção, conta, transferir, fechar e cancelar. */
class FoodController
{
    public function __construct(private FoodService $food, private TenantContext $context) {}

    /** Mesas da filial com a comanda aberta de cada uma, mais as comandas avulsas abertas. */
    public function floor(Request $request): JsonResponse
    {
        $branchId = $request->validate(['branch_id' => ['required', 'uuid']])['branch_id'];
        $tabs = FoodTab::query()->where('branch_id', $branchId)->where('status', 'open')->orderBy('number')->get();
        $totals = FoodTabItem::query()->whereIn('tab_id', $tabs->pluck('id'))->where('status', '!=', 'canceled')
            ->selectRaw('tab_id, sum(round(quantity * unit_price_cents)) as total, count(*) filter (where status = \'ready\') as ready')->groupBy('tab_id')->get()->keyBy('tab_id');
        $present = fn (FoodTab $t) => self::tab($t) + ['total_cents' => (int) ($totals[$t->id]->total ?? 0), 'ready_items' => (int) ($totals[$t->id]->ready ?? 0)];

        return ApiResponse::success([
            'tables' => FoodTable::query()->where('branch_id', $branchId)->where('active', true)->orderBy('number')->get()
                ->map(fn (FoodTable $m) => $m->only(['id', 'number', 'name', 'seats']) + ['tabs' => $tabs->where('table_id', $m->id)->values()->map($present)->all()])->all(),
            // Comandas avulsas do salão e do balcão; delivery e retirada ficam no quadro de pedidos.
            'loose_tabs' => $tabs->whereNull('table_id')->whereIn('kind', ['table', 'counter'])->values()->map($present)->all(),
            'delivery_fee_cents' => (int) ($this->context->tenant()?->food_delivery_fee_cents ?? 0),
            'service_fee_pct' => (string) ($this->context->tenant()?->food_service_fee_pct ?? '10'),
            // O fechamento usa o mesmo caixa do PDV: formas de pagamento, caixas abertos, NFC-e, Pix e maquininhas.
            'checkout' => array_intersect_key(app(PosController::class)->bootstrap()->getData(true)['data'],
                array_flip(['payment_methods', 'cash_sessions', 'requires_cash_session', 'fiscal', 'online_payments', 'branches'])),
        ]);
    }

    /** Cardápio para lançar: produtos ativos (busca por nome/código), preço da tabela padrão e se têm opções. */
    public function menu(Request $request, PriceResolver $prices): JsonResponse
    {
        $q = trim((string) $request->validate(['q' => ['nullable', 'string', 'max:60']])['q'] ?? '');
        $products = Product::query()->where('active', true)->where('type', 'product')
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('name', 'ilike', '%'.addcslashes($q, '%_\\').'%')->orWhereRaw('lower(code) = ?', [mb_strtolower($q)])))
            ->orderBy('name')->limit(40)->get();
        $withOptions = ModifierGroup::query()->whereIn('product_id', $products->pluck('id'))->distinct()->pluck('product_id')->all();

        return ApiResponse::success($products->map(fn (Product $p) => ['id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'price_cents' => $prices->priceFor($p)['price_cents'],
            'station' => $p->kitchen_station ?: 'cozinha', 'has_options' => in_array($p->id, $withOptions, true)])->all());
    }

    public function open(Request $request): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => ['required', 'uuid'], 'table_id' => ['nullable', 'uuid'], 'label' => ['nullable', 'string', 'max:80'], 'people' => ['nullable', 'integer', 'between:1,99'],
            'kind' => ['nullable', Rule::in(['table', 'counter', 'delivery', 'takeout'])], 'customer_name' => ['nullable', 'string', 'max:120'],
            'customer_phone' => ['nullable', 'string', 'max:20'], 'address' => ['nullable', 'array'],
            'address.street' => ['nullable', 'string', 'max:120'], 'address.number' => ['nullable', 'string', 'max:20'], 'address.complement' => ['nullable', 'string', 'max:60'],
            'address.district' => ['nullable', 'string', 'max:60'], 'address.city' => ['nullable', 'string', 'max:60'], 'address.reference' => ['nullable', 'string', 'max:120'],
            'delivery_fee_cents' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ]);
        $kind = $data['kind'] ?? 'table';
        $address = isset($data['address']) ? array_intersect_key($data['address'], array_flip(['street', 'number', 'complement', 'district', 'city', 'reference'])) : null;
        $tab = $this->food->open($this->context->tenant(), Branch::query()->findOrFail($data['branch_id']), in_array($kind, ['delivery', 'takeout'], true) ? null : ($data['table_id'] ?? null),
            $data['label'] ?? null, (int) ($data['people'] ?? 1), ['kind' => $kind, 'customer_name' => $data['customer_name'] ?? null, 'customer_phone' => $data['customer_phone'] ?? null,
                'address' => $address, 'delivery_fee_cents' => $data['delivery_fee_cents'] ?? null]);

        return ApiResponse::success($this->detail($tab), 201);
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success($this->detail(FoodTab::query()->findOrFail($id)));
    }

    public function addItems(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:50'], 'items.*.product_id' => ['required', 'uuid'], 'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:9999'],
            'items.*.modifier_ids' => ['nullable', 'array'], 'items.*.modifier_ids.*' => ['uuid'], 'items.*.notes' => ['nullable', 'string', 'max:200'],
            'send' => ['boolean'],
        ]);
        $tab = $this->food->addItems(FoodTab::query()->findOrFail($id), $data['items']);
        if ($data['send'] ?? false) {
            $this->food->send($tab);
        }

        return ApiResponse::success($this->detail($tab), 201);
    }

    public function send(string $id): JsonResponse
    {
        $tab = FoodTab::query()->findOrFail($id);
        $sent = $this->food->send($tab);

        return ApiResponse::success($this->detail($tab) + ['sent' => $sent]);
    }

    public function bill(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['with_service_fee' => ['nullable', 'boolean'], 'people' => ['nullable', 'integer', 'between:1,99']]);

        return ApiResponse::success($this->food->bill(FoodTab::query()->findOrFail($id), $request->boolean('with_service_fee', true), $data['people'] ?? null));
    }

    public function transfer(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['table_id' => ['nullable', 'uuid']]);

        return ApiResponse::success($this->detail($this->food->transfer(FoodTab::query()->findOrFail($id), $data['table_id'] ?? null)));
    }

    public function close(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'cash_session_id' => ['nullable', 'uuid'], 'document' => ['nullable', Rule::in(['nfce', 'nfe', 'none'])], 'with_service_fee' => ['boolean'],
            'customer_document' => ['nullable', 'string', 'max:20'], 'customer_name' => ['nullable', 'string', 'max:200'],
            'payments' => ['required', 'array', 'min:1', 'max:10'], 'payments.*.payment_method_id' => ['required', 'uuid'],
            'payments.*.amount_cents' => ['required', 'integer', 'min:1'], 'payments.*.charge_id' => ['nullable', 'uuid', 'distinct'],
        ], ['payments.required' => 'Informe o pagamento.']);
        $result = $this->food->close($this->context->tenant(), FoodTab::query()->findOrFail($id), $data);

        return ApiResponse::success(['order_id' => $result['order']->id, 'order_number' => $result['order']->number, 'change_cents' => $result['change_cents'],
            'document' => $result['document']?->only(['id', 'model', 'number', 'status']), 'document_error' => $result['document_error']], 201);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        $reason = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']])['reason'];

        return ApiResponse::success($this->detail($this->food->cancel(FoodTab::query()->findOrFail($id), $reason)));
    }

    public function cancelItem(Request $request, string $itemId): JsonResponse
    {
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:255']])['reason'] ?? null;
        $item = $this->food->cancelItem(FoodTabItem::query()->findOrFail($itemId), $reason);

        return ApiResponse::success($this->detail(FoodTab::query()->findOrFail($item->tab_id)));
    }

    /** @return array<string, mixed> */
    private function detail(FoodTab $tab): array
    {
        $tab->load(['items', 'table']);

        return self::tab($tab) + [
            'table' => $tab->table?->only(['id', 'number', 'name']),
            'items' => $tab->items->map(fn (FoodTabItem $i) => $i->only(['id', 'product_id', 'description', 'modifiers', 'notes', 'station', 'status', 'cancel_reason'])
                + ['quantity' => (string) $i->quantity, 'unit_price_cents' => $i->unit_price_cents, 'total_cents' => $i->totalCents(),
                    'sent_at' => $i->sent_at?->toIso8601String()])->all(),
            'bill' => $this->food->bill($tab),
        ];
    }

    /** @return array<string, mixed> */
    public static function tab(FoodTab $t): array
    {
        return $t->only(['id', 'number', 'branch_id', 'table_id', 'label', 'people', 'status', 'sales_order_id', 'cancel_reason',
            'kind', 'customer_name', 'customer_phone', 'address', 'delivery_fee_cents', 'delivery_status', 'driver'])
            + ['service_fee_pct' => (string) $t->service_fee_pct, 'opened_at' => $t->opened_at?->toIso8601String(), 'closed_at' => $t->closed_at?->toIso8601String(),
                'dispatched_at' => $t->dispatched_at?->toIso8601String(), 'delivered_at' => $t->delivered_at?->toIso8601String()];
    }
}
