<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Modules\Billing\Models\Invoice;
use App\Modules\Finance\Models\Title;
use App\Modules\Payments\Models\PaymentAccount;
use App\Modules\Payments\Models\PaymentCharge;
use App\Modules\Payments\Services\ChargeService;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Cobranças: gerar para um título a receber (empresa) ou uma fatura (revendedor/plataforma), listar, consultar
 * de novo no provedor e cancelar. Quem paga a fatura (empresa/revendedor cliente) só vê as cobranças dela.
 */
class ChargeController
{
    public function __construct(private ChargeService $charges, private TenantContext $context) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['payable_type' => ['required', Rule::in(['title', 'invoice'])], 'payable_id' => ['required', 'uuid']]);
        $rows = $this->visible()->where('payable_type', $data['payable_type'])->where('payable_id', $data['payable_id'])->latest()->limit(20)->get();

        return ApiResponse::success($rows->map(self::present(...))->all());
    }

    public function forTitle(Request $request): JsonResponse
    {
        $data = $request->validate(['title_id' => ['required', 'uuid'], 'method' => ['required', Rule::in(array_keys(PaymentAccount::METHODS))]]);

        return ApiResponse::success(self::present($this->charges->forTitle(Title::query()->findOrFail($data['title_id']), $data['method'])), 201);
    }

    public function forInvoice(Request $request): JsonResponse
    {
        $data = $request->validate(['invoice_id' => ['required', 'uuid'], 'method' => ['required', Rule::in(array_keys(PaymentAccount::METHODS))]]);
        $invoice = Invoice::query()->findOrFail($data['invoice_id']);
        // Só quem vende a fatura gera a cobrança: plataforma (fatura de revendedor) ou o revendedor dono (fatura de empresa).
        abort_unless($this->context->isPlatform() ? $invoice->tenant_id === null : ($invoice->tenant_id !== null && $invoice->reseller_id === $this->context->resellerId() && $this->context->tenantId() === null), 403);

        return ApiResponse::success(self::present($this->charges->forInvoice($invoice, $data['method'])), 201);
    }

    public function refresh(string $id): JsonResponse
    {
        return ApiResponse::success(self::present($this->charges->refresh($this->owned()->findOrFail($id))));
    }

    public function cancel(string $id): JsonResponse
    {
        return ApiResponse::success(self::present($this->charges->cancel($this->owned()->findOrFail($id))));
    }

    /** Cobranças de quem vende (o dono da conta de recebimento). @return Builder<PaymentCharge> */
    private function owned(): Builder
    {
        if ($this->context->tenantId() !== null) {
            return PaymentCharge::query()->where('tenant_id', $this->context->tenantId());
        }

        return PaymentCharge::query()->whereNull('tenant_id')->when($this->context->isPlatform(), fn ($q) => $q->whereNull('reseller_id'),
            fn ($q) => $q->where('reseller_id', $this->context->resellerId()));
    }

    /** Do vendedor ou do cliente que paga (só leitura). @return Builder<PaymentCharge> */
    private function visible(): Builder
    {
        $tenantId = $this->context->tenantId();
        $resellerId = $this->context->resellerId();

        return PaymentCharge::query()->where(fn ($q) => $q->whereIn('id', $this->owned()->select('id'))
            ->when($tenantId, fn ($w) => $w->orWhere('customer_tenant_id', $tenantId))
            ->when($tenantId === null && $resellerId, fn ($w) => $w->orWhere('customer_reseller_id', $resellerId)));
    }

    /** @return array<string, mixed> */
    public static function present(PaymentCharge $c): array
    {
        return $c->only(['id', 'payable_type', 'payable_id', 'method', 'amount_cents', 'status', 'provider_id', 'provider_status', 'pix_code', 'pix_qr_base64',
            'boleto_url', 'boleto_barcode', 'checkout_url', 'paid_cents', 'fee_cents', 'error'])
            + ['status_label' => PaymentCharge::STATUSES[$c->status] ?? $c->status, 'method_label' => (PaymentAccount::METHODS + ['point' => 'Cartão na maquininha'])[$c->method] ?? $c->method,
                'expires_at' => $c->expires_at?->toIso8601String(), 'paid_at' => $c->paid_at?->toIso8601String(), 'created_at' => $c->created_at?->toIso8601String()];
    }
}
