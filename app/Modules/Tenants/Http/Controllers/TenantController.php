<?php

namespace App\Modules\Tenants\Http\Controllers;

use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use App\Modules\Tenants\Services\TenancyLimits;
use App\Modules\Tenants\Support\TenancyPresenter;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Empresas (tenants). Revendedor e plataforma criam e alteram tudo;
 * a própria empresa altera só os dados cadastrais (nunca status nem limites).
 */
class TenantController
{
    private const SELF_EDITABLE = ['legal_name', 'trade_name', 'timezone'];

    public function __construct(private TenantContext $context, private TenancyLimits $limits) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['active', 'suspended'])],
            'reseller_id' => ['nullable', 'uuid'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = Tenant::query()
            ->when($data['q'] ?? null, function ($query, $term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $query->where(fn ($q) => $q->where('legal_name', 'ilike', $like)->orWhere('trade_name', 'ilike', $like)->orWhere('tax_id', 'like', $like));
            })
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($data['reseller_id'] ?? null, fn ($q, $id) => $q->where('reseller_id', $id))
            ->orderBy('legal_name')
            ->paginate($data['per_page'] ?? 25);

        return ApiResponse::paginated($page, $page->getCollection()->map(TenancyPresenter::tenant(...))->all());
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success(TenancyPresenter::tenant(Tenant::findOrFail($id)));
    }

    public function store(Request $request): JsonResponse
    {
        abort_if($this->context->tenantId() !== null, 403);

        $rules = $this->rules();
        if ($this->context->isPlatform()) {
            $rules['reseller_id'] = ['required', 'uuid'];
        }
        $data = $request->validate($rules);

        $reseller = Reseller::findOrFail($this->context->isPlatform() ? $data['reseller_id'] : $this->context->resellerId());
        $this->ensureUniqueTaxId($data['tax_id'] ?? null, $reseller->id);
        $this->limits->ensureCanAddTenant($reseller);

        $tenant = Tenant::create(['reseller_id' => $reseller->id] + $data + ['status' => 'active']);

        return ApiResponse::success(TenancyPresenter::tenant($tenant), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);
        $rules = array_map(fn (array $r) => ['sometimes', ...$r], $this->rules());

        // A empresa não altera o próprio status nem os próprios limites.
        if ($this->context->tenantId() !== null) {
            $rules = array_intersect_key($rules, array_flip(self::SELF_EDITABLE));
        }

        $data = $request->validate($rules);
        if (array_key_exists('tax_id', $data)) {
            $this->ensureUniqueTaxId($data['tax_id'], $tenant->reseller_id, $tenant->id);
        }
        $tenant->update($data);

        return ApiResponse::success(TenancyPresenter::tenant($tenant));
    }

    /**
     * Suspende ou reativa várias empresas de uma vez (revendedor/plataforma).
     * Empresas fora do escopo são ignoradas; cada alteração entra na auditoria.
     */
    public function bulkStatus(Request $request): JsonResponse
    {
        abort_if($this->context->tenantId() !== null, 403);
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['uuid'],
            'status' => ['required', Rule::in(['active', 'suspended'])],
        ]);

        $updated = 0;
        Tenant::query()->whereIn('id', $data['ids'])->where('status', '!=', $data['status'])->each(function (Tenant $tenant) use ($data, &$updated) {
            $tenant->update(['status' => $data['status']]);
            $updated++;
        });

        return ApiResponse::success(['updated' => $updated]);
    }

    /** @return array<string, array<int, mixed>> */
    private function rules(): array
    {
        return [
            'legal_name' => ['required', 'string', 'max:200'],
            'trade_name' => ['nullable', 'string', 'max:200'],
            'tax_id' => ['nullable', 'string', 'regex:/^(\d{11}|\d{14})$/'], // CPF ou CNPJ, só dígitos
            'status' => ['filled', Rule::in(['active', 'suspended'])],
            'timezone' => ['filled', 'timezone:all'],
            'max_users' => ['nullable', 'integer', 'min:0'],
            'max_branches' => ['nullable', 'integer', 'min:0'],
        ];
    }

    private function ensureUniqueTaxId(?string $taxId, string $resellerId, ?string $ignoreId = null): void
    {
        if ($taxId === null) {
            return;
        }
        validator(['tax_id' => $taxId], [
            'tax_id' => [Rule::unique('tenants', 'tax_id')->where('reseller_id', $resellerId)->ignore($ignoreId)],
        ])->validate();
    }
}
