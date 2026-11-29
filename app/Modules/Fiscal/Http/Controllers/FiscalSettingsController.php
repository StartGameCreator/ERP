<?php

namespace App\Modules\Fiscal\Http\Controllers;

use App\Modules\Fiscal\Services\Assessments\IrpjCsllAssessment;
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
        $data = $request->validate([
            'exclude_icms_from_pis_cofins' => ['required', 'boolean'],
            // Presunção do IRPJ/CSLL no Lucro Presumido (%); nulo = padrão legal (8/12 mercadorias, 32/32 serviços).
            'presumption' => ['nullable', 'array:goods_irpj,goods_csll,services_irpj,services_csll'],
            'presumption.*' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);
        $tenant = Tenant::query()->findOrFail($this->context->tenantId());
        $tenant->fiscal_exclude_icms_from_pis_cofins = $data['exclude_icms_from_pis_cofins'];
        // Só mexe na presunção quando ela é enviada (o botão do Tema 69 não apaga o ajuste da empresa).
        if (array_key_exists('presumption', $data)) {
            $presumption = $data['presumption'] !== null ? array_map(fn ($v) => number_format((float) $v, 2, '.', ''), $data['presumption']) : null;
            $tenant->fiscal_presumption = $presumption !== null && $presumption !== array_intersect_key(IrpjCsllAssessment::DEFAULT_PRESUMPTION, $presumption) ? $presumption : null;
        }
        $tenant->save();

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

        $tenant = Tenant::query()->findOrFail($tenantId);

        return [
            'exclude_icms_from_pis_cofins' => (bool) $tenant->fiscal_exclude_icms_from_pis_cofins,
            'presumption' => array_merge(IrpjCsllAssessment::DEFAULT_PRESUMPTION, $tenant->fiscal_presumption ?? []),
            'presumption_customized' => $tenant->fiscal_presumption !== null,
            'simples_credit_rates' => DB::table('simples_credit_rates')->where('tenant_id', $tenantId)->orderByDesc('period')->limit(24)->get(['period', 'rate'])
                ->map(fn ($r) => ['period' => substr($r->period, 0, 7), 'rate' => $r->rate])->all(),
        ];
    }
}
