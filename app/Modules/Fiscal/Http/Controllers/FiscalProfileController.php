<?php

namespace App\Modules\Fiscal\Http\Controllers;

use App\Modules\Fiscal\Models\FiscalProfile;
use App\Modules\Fiscal\Services\FiscalProfileService;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Regime tributário da empresa: vigente + histórico. Definir um novo encerra o atual na véspera. */
class FiscalProfileController
{
    public function __construct(private FiscalProfileService $profiles, private TenantContext $context) {}

    public function show(): JsonResponse
    {
        $tenantId = $this->context->tenantId();
        $current = $this->profiles->current($tenantId);
        $history = FiscalProfile::query()->orderByDesc('valid_from')->get();

        return ApiResponse::success([
            'current' => $current ? self::present($current) : null,
            'history' => $history->map(self::present(...))->all(),
            'regimes' => FiscalProfile::REGIMES,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'regime' => ['required', Rule::in(array_keys(FiscalProfile::REGIMES))],
            'valid_from' => ['required', 'date'],
            'simples_annexes' => ['nullable', 'array'],
            'simples_annexes.*' => [Rule::in(['I', 'II', 'III', 'IV', 'V'])],
            'simples_sublimit_exceeded' => ['boolean'],
            'irpj_period' => ['nullable', Rule::in(['quarterly', 'annual_estimate'])],
            'estimate_method' => ['nullable', Rule::in(['revenue', 'balance'])],
            'main_cnae' => ['nullable', 'regex:/^\d{7}$/'],
            'secondary_cnaes' => ['nullable', 'array', 'max:99'],
            'secondary_cnaes.*' => ['regex:/^\d{7}$/'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        return ApiResponse::success(self::present($this->profiles->define($this->context->tenantId(), $data)), 201);
    }

    /** @return array<string,mixed> */
    public static function present(FiscalProfile $p): array
    {
        return $p->only(['id', 'regime', 'crt', 'pis_cofins_regime', 'irpj_period', 'estimate_method', 'simples_annexes', 'simples_sublimit_exceeded', 'main_cnae', 'secondary_cnaes', 'notes'])
            + ['regime_label' => FiscalProfile::REGIMES[$p->regime] ?? $p->regime, 'valid_from' => $p->valid_from->toDateString(), 'valid_until' => $p->valid_until?->toDateString()];
    }
}
