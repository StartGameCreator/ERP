<?php

namespace App\Modules\Billing\Http\Controllers;

use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\Subscription;
use App\Modules\Billing\Support\BillingPresenter;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;

/** "Minha assinatura": a empresa vê a sua; o usuário do revendedor vê a do revendedor com a plataforma. */
class MyBillingController
{
    public function __construct(private TenantContext $tenancy) {}

    public function __invoke(): JsonResponse
    {
        abort_if($this->tenancy->isPlatform() || $this->tenancy->resellerId() === null, 404);
        $tenantId = $this->tenancy->tenantId();

        $own = fn ($query) => $tenantId !== null
            ? $query->where('tenant_id', $tenantId)
            : $query->whereNull('tenant_id')->where('reseller_id', $this->tenancy->resellerId());

        $subscription = $own(Subscription::query())->with(['plan.prices', 'tenant', 'reseller'])->where('status', '!=', 'canceled')->latest()->first();
        $invoices = $own(Invoice::query())->with(['tenant', 'subscription.reseller'])->orderByDesc('due_at')->limit(24)->get();
        $catalog = (array) config('erp.modules');
        $modules = ($tenantId !== null ? $this->tenancy->tenant()?->modules : $this->tenancy->reseller()?->modules) ?? [];

        return ApiResponse::success([
            'subscription' => $subscription ? BillingPresenter::subscription($subscription) + ['plan_details' => BillingPresenter::plan($subscription->plan)] : null,
            'invoices' => $invoices->map(BillingPresenter::invoice(...))->all(),
            'modules' => collect($modules)->filter(fn ($c) => isset($catalog[$c]))->map(fn ($c) => ['code' => $c, 'name' => $catalog[$c]])->values()->all(),
        ]);
    }
}
