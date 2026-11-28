<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Support\TenantContext;
use App\Modules\Trade\Models\PurchaseOrder;
use App\Modules\Trade\Models\ReturnDocument;
use App\Modules\Trade\Services\PurchaseService;
use App\Modules\Trade\Services\ReturnedQuantities;
use App\Modules\Trade\Support\TradeRules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PurchaseOrderController
{
    public function __construct(private PurchaseService $purchases, private TenantContext $context) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', 'string', 'max:20'],
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = PurchaseOrder::query()->with(['supplier:id,name,trade_name', 'branch:id,name'])
            ->when($data['status'] ?? null, fn (Builder $q, string $s) => $q->where('status', $s))
            ->when($data['q'] ?? null, function (Builder $query, string $term) {
                $query->where(fn (Builder $q) => $q->whereHas('supplier', fn (Builder $c) => $c->where('name', 'ilike', '%'.addcslashes($term, '%_\\').'%'))
                    ->when(ctype_digit($term), fn (Builder $n) => $n->orWhere('number', (int) $term)));
            })
            ->orderByDesc('number')
            ->paginate($data['per_page'] ?? 25);

        return ApiResponse::paginated($page, $page->getCollection()->map(fn (PurchaseOrder $o) => self::summary($o))->all());
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success($this->detail(PurchaseOrder::findOrFail($id)));
    }

    public function store(Request $request): JsonResponse
    {
        $order = $this->purchases->saveDraft(null, $request->validate($this->rules()) + ['tenant_id' => $this->context->tenantId()]);

        return ApiResponse::success($this->detail($order), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $order = PurchaseOrder::findOrFail($id);

        return ApiResponse::success($this->detail($this->purchases->saveDraft($order, $request->validate($this->rules()) + ['tenant_id' => $order->tenant_id])));
    }

    public function action(string $id, string $action): JsonResponse
    {
        $order = PurchaseOrder::findOrFail($id);
        $result = match ($action) {
            'send' => $this->purchases->send($order),
            'receive' => $this->purchases->receive($order),
            'cancel' => $this->purchases->cancel($order),
        };

        return ApiResponse::success($this->detail($result->fresh()));
    }

    public function returnItems(Request $request, string $id): JsonResponse
    {
        $order = PurchaseOrder::findOrFail($id);
        $data = $request->validate(TradeRules::returnItems());
        $document = $this->purchases->returnItems($order, $data['items'], $data['reason']);

        return ApiResponse::success(['id' => $document->id, 'number' => $document->number, 'total_cents' => $document->total_cents], 201);
    }

    /** @return array<string, array<int, mixed>> */
    private function rules(): array
    {
        return [
            'branch_id' => ['required', 'uuid', TradeRules::own('branches')],
            'supplier_id' => ['required', 'uuid', TradeRules::personWithRole('supplier')],
            'payment_term_id' => ['nullable', 'uuid', TradeRules::own('payment_terms')],
            'issue_date' => ['nullable', 'date'],
            'expected_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ] + TradeRules::items(true);
    }

    /** @return array<string,mixed> */
    public static function summary(PurchaseOrder $o): array
    {
        return [
            'id' => $o->id, 'number' => $o->number, 'status' => $o->status,
            'supplier' => ['id' => $o->supplier_id, 'name' => $o->supplier ? ($o->supplier->trade_name ?: $o->supplier->name) : null],
            'branch' => ['id' => $o->branch_id, 'name' => $o->branch?->name],
            'issue_date' => $o->issue_date?->toDateString(), 'expected_date' => $o->expected_date?->toDateString(), 'total_cents' => $o->total_cents,
        ];
    }

    /** @return array<string,mixed> */
    private function detail(PurchaseOrder $o): array
    {
        $o->load(['items', 'supplier', 'branch']);
        $returned = $o->status === 'received' ? ReturnedQuantities::forPurchase($o) : [];

        return self::summary($o) + [
            'payment_term_id' => $o->payment_term_id, 'notes' => $o->notes, 'received_at' => $o->received_at?->toIso8601String(),
            'items' => $o->items->map(fn ($i) => [
                'product_id' => $i->product_id, 'description' => $i->description, 'quantity' => (string) $i->quantity,
                'unit_cost_cents' => $i->unit_cost_cents, 'total_cents' => $i->total_cents, 'returned_quantity' => $returned[$i->product_id] ?? '0.000',
            ])->all(),
            'returns' => ReturnDocument::query()->where('purchase_order_id', $o->id)->orderBy('number')->get(['id', 'number', 'total_cents', 'reason', 'created_at'])
                ->map(fn ($r) => ['id' => $r->id, 'number' => $r->number, 'total_cents' => $r->total_cents, 'reason' => $r->reason, 'created_at' => $r->created_at?->toIso8601String()])->all(),
        ];
    }
}
