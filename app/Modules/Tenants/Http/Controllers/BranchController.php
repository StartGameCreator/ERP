<?php

namespace App\Modules\Tenants\Http\Controllers;

use App\Modules\Fiscal\Support\FiscalRules;
use App\Modules\MasterData\Rules\BrazilianDocument;
use App\Modules\MasterData\Support\Br;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Tenant;
use App\Modules\Tenants\Services\TenancyLimits;
use App\Modules\Tenants\Support\TenancyPresenter;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Filiais da empresa. Usuário de empresa trabalha na própria; revendedor e plataforma informam a empresa. */
class BranchController
{
    public function __construct(private TenantContext $context, private TenancyLimits $limits) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'tenant_id' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = Branch::query()
            ->when($data['tenant_id'] ?? null, fn ($q, $id) => $q->where('tenant_id', $id))
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->orderByDesc('is_headquarters')->orderBy('name')
            ->paginate($data['per_page'] ?? 25);

        return ApiResponse::paginated($page, $page->getCollection()->map(TenancyPresenter::branch(...))->all());
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success(TenancyPresenter::branch(Branch::findOrFail($id)));
    }

    public function store(Request $request): JsonResponse
    {
        $this->normalizeFiscal($request);
        $data = $request->validate([
            'tenant_id' => [$this->context->tenantId() === null ? 'required' : 'prohibited', 'uuid'],
            ...$this->rules(),
        ]);

        $tenant = $this->targetTenant($data['tenant_id'] ?? $this->context->tenantId());
        $this->ensureUniqueCode($data['code'], $tenant->id);
        $this->ensureFiscal($data, $tenant);
        $this->limits->ensureCanAddBranch($tenant);

        $branch = DB::transaction(function () use ($tenant, $data) {
            $branch = Branch::create(['tenant_id' => $tenant->id] + $data + ['status' => 'active']);
            $this->keepSingleHeadquarters($branch);

            return $branch;
        });

        return ApiResponse::success(TenancyPresenter::branch($branch), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $branch = Branch::findOrFail($id);
        $this->normalizeFiscal($request);
        $data = $request->validate(array_map(fn (array $r) => ['sometimes', ...$r], $this->rules($request->input('uf', $branch->uf))));
        $this->ensureFiscal($data + $branch->only(['cnpj', 'uf']), $branch->tenant, $branch->id);

        if (array_key_exists('code', $data)) {
            $this->ensureUniqueCode($data['code'], $branch->tenant_id, $branch->id);
        }

        DB::transaction(function () use ($branch, $data) {
            $branch->update($data);
            $this->keepSingleHeadquarters($branch);
        });

        return ApiResponse::success(TenancyPresenter::branch($branch));
    }

    public function destroy(string $id): JsonResponse
    {
        Branch::findOrFail($id)->delete();

        return ApiResponse::success(null);
    }

    /** @return array<string, array<int, mixed>> */
    private function rules(?string $uf = null): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'code' => ['required', 'string', 'max:30'],
            'is_headquarters' => ['boolean'],
            'address' => ['nullable', 'array:street,number,complement,district,city,state,zip'],
            'address.*' => ['nullable', 'string', 'max:150'],
            'status' => ['filled', Rule::in(['active', 'inactive'])],
            'cnpj' => ['nullable', new BrazilianDocument('company')],
            'state_registration' => ['nullable', 'string', 'max:14', 'regex:/^(\d+|ISENTO)$/'],
            'municipal_registration' => ['nullable', 'string', 'max:20'],
            'uf' => ['nullable', Rule::in(Br::UF)],
            'city_ibge' => ['nullable', 'regex:/^\d{7}$/', FiscalRules::municipality($uf ?? request()->input('uf'))],
        ];
    }

    private function normalizeFiscal(Request $request): void
    {
        $fields = [];
        if ($request->has('cnpj')) {
            $fields['cnpj'] = Br::digits($request->input('cnpj'));
        }
        if ($request->has('state_registration')) {
            $fields['state_registration'] = FiscalRules::normalizeIe($request->input('state_registration'));
        }
        if ($request->filled('uf')) {
            $fields['uf'] = mb_strtoupper(trim((string) $request->input('uf')));
        }
        $request->merge($fields);
    }

    /**
     * A filial é estabelecimento da mesma pessoa jurídica: raiz do CNPJ (8 primeiros dígitos) igual à da
     * empresa. CNPJ não se repete entre filiais. Emitir nota exige CNPJ + UF (cobrado na emissão).
     *
     * @param  array<string,mixed>  $data
     */
    private function ensureFiscal(array $data, Tenant $tenant, ?string $ignoreId = null): void
    {
        $cnpj = $data['cnpj'] ?? null;
        if ($cnpj === null) {
            return;
        }
        $root = Br::digits($tenant->tax_id);
        if ($root !== null && strlen($root) === 14 && substr($root, 0, 8) !== substr($cnpj, 0, 8)) {
            throw ValidationException::withMessages(['cnpj' => 'O CNPJ da filial deve ter a mesma raiz (8 primeiros dígitos) do CNPJ da empresa.']);
        }
        validator(['cnpj' => $cnpj], [
            'cnpj' => [Rule::unique('branches', 'cnpj')->whereNull('deleted_at')->ignore($ignoreId)],
        ], ['cnpj.unique' => 'Este CNPJ já está em outra filial.'])->validate();
    }

    /** Empresa fora do escopo do usuário é tratada como inexistente. */
    private function targetTenant(string $tenantId): Tenant
    {
        $tenant = Tenant::query()->find($tenantId);
        if ($tenant === null) {
            throw ValidationException::withMessages(['tenant_id' => 'Empresa não encontrada.']);
        }

        return $tenant;
    }

    private function ensureUniqueCode(string $code, string $tenantId, ?string $ignoreId = null): void
    {
        validator(['code' => $code], [
            'code' => [Rule::unique('branches', 'code')->where('tenant_id', $tenantId)->ignore($ignoreId)],
        ])->validate();
    }

    private function keepSingleHeadquarters(Branch $branch): void
    {
        if ($branch->is_headquarters) {
            Branch::query()->where('tenant_id', $branch->tenant_id)->whereKeyNot($branch->id)->update(['is_headquarters' => false]);
        }
    }
}
