<?php

namespace App\Modules\Billing\Http\Controllers;

use App\Modules\Billing\Http\Concerns\ActsAsSeller;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Services\BillingService;
use App\Modules\Billing\Support\BillingPresenter;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** Faturas emitidas pelo vendedor, com baixa manual (o gateway de pagamento entra na Fase 10). */
class InvoiceController
{
    use ActsAsSeller;

    public const METHODS = ['pix', 'boleto', 'cartao', 'transferencia', 'dinheiro', 'outro'];

    public function __construct(private TenantContext $tenancy, private BillingService $billing) {}

    protected function context(): TenantContext
    {
        return $this->tenancy;
    }

    public function index(Request $request): JsonResponse
    {
        $this->ensureSeller();
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'paid', 'void', 'overdue'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = $this->sold(Invoice::query())
            ->with(['tenant', 'subscription.reseller'])
            ->when($data['status'] ?? null, fn ($q, $s) => $s === 'overdue'
                ? $q->where('status', 'open')->where('due_at', '<', now())
                : $q->where('status', $s))
            ->orderByDesc('due_at')
            ->paginate($data['per_page'] ?? 25);

        return ApiResponse::paginated($page, $page->getCollection()->map(BillingPresenter::invoice(...))->all());
    }

    public function pay(Request $request, string $id): JsonResponse
    {
        $this->ensureSeller();
        $invoice = $this->sold(Invoice::query(), true)->findOrFail($id);
        $data = $request->validate([
            'method' => ['required', Rule::in(self::METHODS)],
            'paid_at' => ['nullable', 'date', 'before_or_equal:now'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $this->billing->markPaid($invoice, $data['method'], isset($data['paid_at']) ? Carbon::parse($data['paid_at']) : null, $data['notes'] ?? null, $request->user());

        return ApiResponse::success(BillingPresenter::invoice($invoice->fresh(['tenant', 'subscription.reseller'])));
    }

    public function void(Request $request, string $id): JsonResponse
    {
        $this->ensureSeller();
        $invoice = $this->sold(Invoice::query(), true)->findOrFail($id);
        $data = $request->validate(['notes' => ['required', 'string', 'max:255']]);

        $this->billing->void($invoice, $data['notes']);

        return ApiResponse::success(BillingPresenter::invoice($invoice->fresh(['tenant', 'subscription.reseller'])));
    }
}
