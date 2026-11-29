<?php

namespace App\Modules\Tenants\Http\Controllers;

use App\Modules\Fiscal\Support\FiscalRules;
use App\Modules\Fiscal\Support\Uf;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Support\TenancyPresenter;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Revendedores. Criar e alterar (inclusive limites) é exclusivo da administração da plataforma. */
class ResellerController
{
    public function __construct(private TenantContext $context) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['active', 'suspended'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = Reseller::query()
            ->when($data['q'] ?? null, fn ($q, $term) => $q->where('name', 'ilike', '%'.addcslashes($term, '%_\\').'%'))
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->orderBy('name')
            ->paginate($data['per_page'] ?? 25);

        return ApiResponse::paginated($page, $page->getCollection()->map(TenancyPresenter::reseller(...))->all());
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success(TenancyPresenter::reseller(Reseller::findOrFail($id)));
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($this->context->isPlatform(), 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'slug' => ['required', 'string', 'max:100', 'alpha_dash:ascii', 'unique:resellers,slug'],
            'contact_email' => ['nullable', 'email', 'max:255'],
            'status' => ['nullable', Rule::in(['active', 'suspended'])],
            'max_tenants' => ['nullable', 'integer', 'min:0'],
            'uf' => ['nullable', Rule::in(Uf::all())],
            'city_ibge' => ['nullable', 'required_with:uf', 'regex:/^\d{7}$/', FiscalRules::municipality($request->input('uf'))],
        ]);

        $reseller = DB::transaction(function () use ($data) {
            $reseller = Reseller::create($data + ['status' => 'active']);
            $reseller->brand()->create(['display_name' => $reseller->name]);

            return $reseller;
        });

        return ApiResponse::success(TenancyPresenter::reseller($reseller), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        abort_unless($this->context->isPlatform(), 403);
        $reseller = Reseller::findOrFail($id);

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'slug' => ['sometimes', 'required', 'string', 'max:100', 'alpha_dash:ascii', Rule::unique('resellers', 'slug')->ignore($reseller->id)],
            'contact_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'status' => ['sometimes', 'required', Rule::in(['active', 'suspended'])],
            'max_tenants' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'uf' => ['sometimes', 'nullable', Rule::in(Uf::all())],
            'city_ibge' => ['sometimes', 'nullable', 'required_with:uf', 'regex:/^\d{7}$/', FiscalRules::municipality($request->input('uf', $reseller->uf))],
        ]);

        $reseller->update($data);

        return ApiResponse::success(TenancyPresenter::reseller($reseller));
    }
}
