<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Support\TenantContext;
use App\Modules\Trade\Models\ReturnDocument;
use App\Modules\Trade\Models\SalesOrder;
use App\Modules\Trade\Services\ReturnedQuantities;
use App\Modules\Trade\Services\SalesService;
use App\Modules\Trade\Support\TradeRules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Orçamentos (type=quote) e pedidos de venda (type=order). */
class SalesOrderController
{
    public function __construct(private SalesService $sales, private TenantContext $context) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(['quote', 'order'])],
            'status' => ['nullable', 'string', 'max:20'],
            'q' => ['nullable', 'string', 'max:100'],
            'branch_id' => ['nullable', 'uuid'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = SalesOrder::query()->with(['customer:id,name,trade_name', 'branch:id,name'])
            ->where('type', $data['type'])
            ->when($data['status'] ?? null, fn (Builder $q, string $s) => $q->where('status', $s))
            ->when($data['branch_id'] ?? null, fn (Builder $q, string $b) => $q->where('branch_id', $b))
            ->when($data['q'] ?? null, function (Builder $query, string $term) {
                $query->where(fn (Builder $q) => $q->whereHas('customer', fn (Builder $c) => $c->where('name', 'ilike', '%'.addcslashes($term, '%_\\').'%'))
                    ->when(ctype_digit($term), fn (Builder $n) => $n->orWhere('number', (int) $term)));
            })
            ->orderByDesc('number')
            ->paginate($data['per_page'] ?? 25);

        return ApiResponse::paginated($page, $page->getCollection()->map(fn (SalesOrder $o) => self::summary($o))->all());
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success($this->detail(SalesOrder::findOrFail($id)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['type' => ['required', Rule::in(['quote', 'order'])]] + $this->rules());
        $order = $this->sales->saveDraft(null, $data + ['tenant_id' => $this->context->tenantId()]);

        return ApiResponse::success($this->detail($order), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $order = SalesOrder::findOrFail($id);
        $data = $request->validate($this->rules());

        return ApiResponse::success($this->detail($this->sales->saveDraft($order, $data + ['tenant_id' => $order->tenant_id])));
    }

    public function action(Request $request, string $id, string $action): JsonResponse
    {
        $order = SalesOrder::findOrFail($id);
        $result = match ($action) {
            'confirm' => $this->sales->confirm($order),
            'invoice' => $this->sales->invoice($order),
            'cancel' => $this->sales->cancel($order),
            'approve' => $this->sales->approveQuote($order),
            'convert' => $this->sales->convertQuote($order),
        };

        return ApiResponse::success($this->detail($result->fresh()), $action === 'convert' ? 201 : 200);
    }

    public function returnItems(Request $request, string $id): JsonResponse
    {
        $order = SalesOrder::findOrFail($id);
        $data = $request->validate(TradeRules::returnItems());
        $document = $this->sales->returnItems($order, $data['items'], $data['reason']);

        return ApiResponse::success(['id' => $document->id, 'number' => $document->number, 'total_cents' => $document->total_cents], 201);
    }

    /** @return array<string, array<int, mixed>> */
    private function rules(): array
    {
        return [
            'branch_id' => ['required', 'uuid', TradeRules::own('branches')],
            'customer_id' => ['required', 'uuid', TradeRules::personWithRole('customer')],
            'price_table_id' => ['nullable', 'uuid', TradeRules::own('price_tables')],
            'payment_method_id' => ['nullable', 'uuid', TradeRules::own('payment_methods')],
            'payment_term_id' => ['nullable', 'uuid', TradeRules::own('payment_terms')],
            'issue_date' => ['nullable', 'date'],
            'valid_until' => ['nullable', 'date'],
            'discount_cents' => ['nullable', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
            // Natureza da operação (módulo fiscal): venda ou bonificação; vazio = "Venda" da plataforma.
            'fiscal_operation_id' => ['nullable', 'uuid', Rule::exists('fiscal_operations', 'id')->whereIn('kind', ['sale', 'bonus'])->where('active', true)
                ->where(fn ($q) => $q->whereNull('tenant_id')->orWhere('tenant_id', $this->context->tenantId()))],
        ] + TradeRules::items(false);
    }

    /** @return array<string,mixed> */
    public static function summary(SalesOrder $o): array
    {
        return [
            'id' => $o->id, 'type' => $o->type, 'number' => $o->number, 'status' => $o->status,
            'customer' => ['id' => $o->customer_id, 'name' => $o->customer ? ($o->customer->trade_name ?: $o->customer->name) : null],
            'branch' => ['id' => $o->branch_id, 'name' => $o->branch?->name],
            'issue_date' => $o->issue_date?->toDateString(), 'valid_until' => $o->valid_until?->toDateString(),
            'total_cents' => $o->total_cents, 'quote_id' => $o->quote_id,
        ];
    }

    /** @return array<string,mixed> */
    private function detail(SalesOrder $o): array
    {
        $o->load(['items', 'customer', 'branch']);
        $returned = $o->status === 'invoiced' ? ReturnedQuantities::forSale($o) : [];
        $taxes = DB::table('document_taxes')->where('document_type', 'sales_order')->where('document_id', $o->id)->orderBy('created_at')->get()->groupBy('item_id');

        return self::summary($o) + [
            'price_table_id' => $o->price_table_id, 'payment_method_id' => $o->payment_method_id, 'payment_term_id' => $o->payment_term_id,
            'subtotal_cents' => $o->subtotal_cents, 'discount_cents' => $o->discount_cents, 'notes' => $o->notes,
            'fiscal' => [
                'operation_id' => $o->fiscal_operation_id, 'status' => $o->fiscal_status, 'messages' => $o->fiscal_messages,
                'totals' => $o->tax_totals, 'taxes_added_cents' => $o->taxes_added_cents, 'withheld_cents' => (int) $o->withheld_cents, 'frozen_at' => $o->taxes_frozen_at?->toIso8601String(),
            ],
            'confirmed_at' => $o->confirmed_at?->toIso8601String(), 'invoiced_at' => $o->invoiced_at?->toIso8601String(), 'canceled_at' => $o->canceled_at?->toIso8601String(),
            'items' => $o->items->map(fn ($i) => [
                'product_id' => $i->product_id, 'description' => $i->description, 'quantity' => (string) $i->quantity,
                'unit_price_cents' => $i->unit_price_cents, 'discount_cents' => $i->discount_cents, 'total_cents' => $i->total_cents,
                'returned_quantity' => $returned[$i->product_id] ?? '0.000',
                'cfop' => $i->cfop, 'order_discount_cents' => $i->order_discount_cents, 'taxes_added_cents' => $i->taxes_added_cents,
                'is_service' => $i->product?->type === 'service',
                'tax_steps' => $i->tax_memory['steps'] ?? [],
                'taxes' => ($taxes[$i->id] ?? collect())->map(fn ($t) => ['tax' => $t->tax, 'code' => $t->code, 'base_cents' => (int) $t->base_cents, 'rate' => $t->rate, 'amount_cents' => (int) $t->amount_cents])->values()->all(),
            ])->all(),
            'returns' => ReturnDocument::query()->where('sales_order_id', $o->id)->orderBy('number')->get(['id', 'number', 'total_cents', 'reason', 'created_at'])
                ->map(fn ($r) => ['id' => $r->id, 'number' => $r->number, 'total_cents' => $r->total_cents, 'reason' => $r->reason, 'created_at' => $r->created_at?->toIso8601String()])->all(),
        ];
    }
}
