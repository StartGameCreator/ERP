<?php

namespace App\Modules\Billing\Http\Controllers;

use App\Modules\Billing\Enums\BillingCycle;
use App\Modules\Billing\Http\Concerns\ActsAsSeller;
use App\Modules\Billing\Models\Plan;
use App\Modules\Billing\Models\Subscription;
use App\Modules\Billing\Services\BillingService;
use App\Modules\Billing\Support\BillingPresenter;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Assinaturas vendidas: a plataforma assina revendedores; o revendedor assina as suas empresas. */
class SubscriptionController
{
    use ActsAsSeller;

    public function __construct(private TenantContext $tenancy, private BillingService $billing) {}

    protected function context(): TenantContext
    {
        return $this->tenancy;
    }

    public function index(Request $request): JsonResponse
    {
        $this->ensureSeller();
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['trialing', 'active', 'past_due', 'suspended', 'canceled'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = $this->sold(Subscription::query())
            ->with(['plan', 'tenant', 'reseller'])
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s), fn ($q) => $q->where('status', '!=', 'canceled'))
            ->orderByRaw("case status when 'suspended' then 0 when 'past_due' then 1 when 'trialing' then 2 else 3 end")
            ->orderBy('current_period_end')
            ->paginate($data['per_page'] ?? 25);

        return ApiResponse::paginated($page, $page->getCollection()->map(BillingPresenter::subscription(...))->all());
    }

    public function store(Request $request): JsonResponse
    {
        $this->ensureSeller();
        $data = $request->validate([
            'customer_id' => ['required', 'uuid'],
            'plan_id' => ['required', 'uuid'],
            'cycle' => ['required', Rule::enum(BillingCycle::class)],
        ]);

        $customer = $this->sellerId() === null ? Reseller::query()->find($data['customer_id']) : Tenant::query()->find($data['customer_id']);
        if ($customer === null) {
            throw ValidationException::withMessages(['customer_id' => 'Cliente não encontrado.']);
        }

        $subscription = $this->billing->subscribe($this->plan($data['plan_id']), BillingCycle::from($data['cycle']), $customer);

        return ApiResponse::success(BillingPresenter::subscription($subscription->load(['plan', 'tenant', 'reseller'])), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $this->ensureSeller();
        $subscription = $this->soldSubscription($id);
        if ($subscription->status === 'canceled') {
            throw ValidationException::withMessages(['status' => 'Assinatura cancelada não pode ser alterada.']);
        }
        $data = $request->validate([
            'plan_id' => ['required', 'uuid'],
            'cycle' => ['required', Rule::enum(BillingCycle::class)],
        ]);

        $this->billing->changePlan($subscription, $this->plan($data['plan_id']), BillingCycle::from($data['cycle']));

        return ApiResponse::success(BillingPresenter::subscription($subscription->fresh(['plan', 'tenant', 'reseller'])));
    }

    public function cancel(string $id): JsonResponse
    {
        $this->ensureSeller();
        $subscription = $this->soldSubscription($id);
        if ($subscription->status !== 'canceled') {
            $this->billing->cancel($subscription);
        }

        return ApiResponse::success(BillingPresenter::subscription($subscription->fresh(['plan', 'tenant', 'reseller'])));
    }

    /** Só planos do próprio vendedor. */
    private function plan(string $id): Plan
    {
        $plan = Plan::query()->with('prices')->where('reseller_id', $this->sellerId())->find($id);
        if ($plan === null) {
            throw ValidationException::withMessages(['plan_id' => 'Plano não encontrado.']);
        }

        return $plan;
    }
}
