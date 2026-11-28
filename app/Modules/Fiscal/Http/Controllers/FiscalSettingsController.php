<?php

namespace App\Modules\Fiscal\Http\Controllers;

use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Models\Tenant;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Parâmetros de cálculo da empresa: exclusão do ICMS da base de PIS/COFINS (Tema 69) e a alíquota mensal de
 * crédito de ICMS do Simples Nacional ao adquirente (CSOSN 101/201).
 */
class FiscalSettingsController
{
    public function __construct(private TenantContext $context) {}

    public function show(): JsonResponse
    {
        return ApiResponse::success($this->present());
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(['exclude_icms_from_pis_cofins' => ['required', 'boolean']]);
        Tenant::query()->whereKey($this->context->tenantId())->update(['fiscal_exclude_icms_from_pis_cofins' => $data['exclude_icms_from_pis_cofins']]);

        return ApiResponse::success($this->present());
    }

    /** Uma alíquota por mês (informada de novo, substitui a do mês). */
    public function creditRate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'period' => ['required', 'date_format:Y-m'],
            'rate' => ['required', 'numeric', 'min:0', 'max:100'],
        ], ['period.date_format' => 'Informe o mês no formato AAAA-MM.']);
        $period = $data['period'].'-01';
        $tenantId = $this->context->tenantId();
        $existing = DB::table('simples_credit_rates')->where('tenant_id', $tenantId)->where('period', $period)->value('id');
        $values = ['rate' => $data['rate'], 'user_id' => Auth::id(), 'updated_at' => now()];
        $existing
            ? DB::table('simples_credit_rates')->where('id', $existing)->update($values)
            : DB::table('simples_credit_rates')->insert($values + ['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'period' => $period, 'created_at' => now()]);

        return ApiResponse::success($this->present());
    }

    /** @return array<string, mixed> */
    private function present(): array
    {
        $tenantId = $this->context->tenantId();

        return [
            'exclude_icms_from_pis_cofins' => (bool) Tenant::query()->whereKey($tenantId)->value('fiscal_exclude_icms_from_pis_cofins'),
            'simples_credit_rates' => DB::table('simples_credit_rates')->where('tenant_id', $tenantId)->orderByDesc('period')->limit(24)->get(['period', 'rate'])
                ->map(fn ($r) => ['period' => substr($r->period, 0, 7), 'rate' => $r->rate])->all(),
        ];
    }
}
