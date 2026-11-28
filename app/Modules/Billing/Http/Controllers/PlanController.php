<?php

namespace App\Modules\Billing\Http\Controllers;

use App\Modules\Billing\Enums\BillingCycle;
use App\Modules\Billing\Http\Concerns\ActsAsSeller;
use App\Modules\Billing\Models\Plan;
use App\Modules\Billing\Support\BillingPresenter;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Planos do vendedor: a plataforma (para revendedores) ou o revendedor (para as suas empresas). */
class PlanController
{
    use ActsAsSeller;

    public function __construct(private TenantContext $tenancy) {}

    protected function context(): TenantContext
    {
        return $this->tenancy;
    }

    public function index(Request $request): JsonResponse
    {
        $this->ensureSeller();
        $status = $request->validate(['status' => ['nullable', Rule::in(['active', 'archived'])]])['status'] ?? null;

        $plans = Plan::query()->with('prices')
            ->where('reseller_id', $this->sellerId())
            ->when($status, fn ($q, $s) => $q->where('status', $s))
            ->orderBy('status')->orderBy('name')->get();

        return ApiResponse::success($plans->map(BillingPresenter::plan(...))->all());
    }

    /** Módulos que este vendedor pode incluir nos planos. */
    public function modules(): JsonResponse
    {
        $this->ensureSeller();
        $catalog = (array) config('erp.modules');
        $allowed = $this->allowedModules();

        return ApiResponse::success(collect($allowed)->map(fn (string $code) => ['code' => $code, 'name' => $catalog[$code]])->values()->all());
    }

    public function store(Request $request): JsonResponse
    {
        $this->ensureSeller();
        $data = $this->validated($request);

        $plan = DB::transaction(function () use ($data) {
            $plan = Plan::create(['reseller_id' => $this->sellerId()] + $this->attributes($data));
            $this->syncPrices($plan, $data['prices']);

            return $plan;
        });

        return ApiResponse::success(BillingPresenter::plan($plan->load('prices')), 201);
    }

    /** Alterar o plano não muda o preço de assinaturas existentes (ficam com o valor contratado). */
    public function update(Request $request, string $id): JsonResponse
    {
        $this->ensureSeller();
        $plan = Plan::query()->where('reseller_id', $this->sellerId())->findOrFail($id);
        $data = $this->validated($request);

        DB::transaction(function () use ($plan, $data) {
            $plan->update($this->attributes($data));
            $this->syncPrices($plan, $data['prices']);
        });

        return ApiResponse::success(BillingPresenter::plan($plan->load('prices')));
    }

    /** @return array<string,mixed> */
    private function validated(Request $request): array
    {
        $limitKeys = $this->sellerId() === null ? ['max_tenants'] : ['max_users', 'max_branches'];
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(['active', 'archived'])],
            'trial_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'prices' => ['required', 'array:'.implode(',', array_column(BillingCycle::cases(), 'value'))],
            'prices.*' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'limits' => ['nullable', 'array:'.implode(',', $limitKeys)],
            'limits.*' => ['nullable', 'integer', 'min:0'],
            'modules' => ['present', 'array'],
            'modules.*' => ['string', Rule::in($this->allowedModules())],
        ]);

        if (array_filter($data['prices'], fn ($v) => $v !== null) === []) {
            throw ValidationException::withMessages(['prices' => 'Informe o preço de pelo menos um ciclo.']);
        }

        return $data;
    }

    /** @param  array<string,mixed>  $data */
    private function attributes(array $data): array
    {
        return [
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'status' => $data['status'] ?? 'active',
            'trial_days' => $data['trial_days'] ?? 0,
            'limits' => array_filter($data['limits'] ?? [], fn ($v) => $v !== null),
            'modules' => array_values(array_unique($data['modules'])),
        ];
    }

    /** @param  array<string,?int>  $prices */
    private function syncPrices(Plan $plan, array $prices): void
    {
        foreach (BillingCycle::cases() as $cycle) {
            $amount = $prices[$cycle->value] ?? null;
            $amount === null
                ? $plan->prices()->where('cycle', $cycle->value)->delete()
                : $plan->prices()->updateOrCreate(['cycle' => $cycle->value], ['amount_cents' => $amount]);
        }
    }

    /**
     * A plataforma oferece qualquer módulo do catálogo; o revendedor, só os que o plano dele libera.
     *
     * @return array<int,string>
     */
    private function allowedModules(): array
    {
        $catalog = array_keys((array) config('erp.modules'));

        return $this->sellerId() === null ? $catalog : array_values(array_intersect($catalog, $this->tenancy->reseller()?->modules ?? []));
    }
}
