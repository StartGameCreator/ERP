<?php

namespace App\Modules\Fiscal\Http\Controllers;

use App\Modules\Fiscal\Services\AssessmentService;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Apurações mensais (Simples Nacional e MEI nesta parte): prévia, fechamento, reabertura e dados manuais do RBT12. */
class AssessmentController
{
    public function __construct(private AssessmentService $assessments, private TenantContext $context) {}

    public function show(Request $request): JsonResponse
    {
        $data = $request->validate(['period' => ['required', 'date_format:Y-m']], ['period.date_format' => 'Informe o mês no formato AAAA-MM.']);

        return ApiResponse::success($this->assessments->preview($this->context->tenant(), Carbon::createFromFormat('Y-m-d', $data['period'].'-01')->startOfDay()));
    }

    public function history(): JsonResponse
    {
        $rows = DB::table('tax_assessments')->where('tenant_id', $this->context->tenantId())->orderByDesc('period')->orderByDesc('created_at')->limit(36)
            ->get(['id', 'kind', 'branch_id', 'period', 'status', 'amount_cents', 'due_date', 'title_id', 'closed_at', 'reopened_at', 'reopen_reason'])
            ->map(fn ($r) => (array) $r + ['period_label' => Carbon::parse($r->period)->format('m/Y')])->all();

        return ApiResponse::success($rows);
    }

    public function close(Request $request): JsonResponse
    {
        $data = $request->validate([
            'period' => ['required', 'date_format:Y-m'],
            'kind' => ['required', 'in:simples,mei,icms,ipi,pis_cofins,irpj_csll,irpj_csll_estimate'],
            'branch_id' => ['nullable', 'uuid'],
        ]);

        return ApiResponse::success($this->assessments->close($this->context->tenant(), Carbon::createFromFormat('Y-m-d', $data['period'].'-01')->startOfDay(), $data['kind'], $data['branch_id'] ?? null), 201);
    }

    public function reopen(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:255']], ['reason.min' => 'Explique o motivo da reabertura (mínimo 10 caracteres).']);
        $this->assessments->reopen($this->context->tenant(), $id, $data['reason']);

        return ApiResponse::success(null);
    }

    /** Receita fora do sistema (RBT12), folha (fator "r") e outras receitas (IRPJ/CSLL) dos últimos 13 meses. */
    public function inputs(): JsonResponse
    {
        $tenantId = $this->context->tenantId();
        $saved = DB::table('fiscal_monthly_inputs')->where('tenant_id', $tenantId)->get()->keyBy(fn ($r) => substr($r->period, 0, 7));
        $months = [];
        for ($i = 13; $i >= 1; $i--) {
            $p = now()->startOfMonth()->subMonths($i)->format('Y-m');
            $months[] = ['period' => $p, 'external_revenue_cents' => (int) ($saved[$p]->external_revenue_cents ?? 0), 'payroll_cents' => (int) ($saved[$p]->payroll_cents ?? 0),
                'other_revenue_cents' => (int) ($saved[$p]->other_revenue_cents ?? 0)];
        }

        return ApiResponse::success($months);
    }

    public function saveInputs(Request $request): JsonResponse
    {
        $data = $request->validate([
            'months' => ['required', 'array', 'max:24'],
            'months.*.period' => ['required', 'date_format:Y-m'],
            'months.*.external_revenue_cents' => ['required', 'integer', 'min:0'],
            'months.*.payroll_cents' => ['required', 'integer', 'min:0'],
            'months.*.other_revenue_cents' => ['nullable', 'integer', 'min:0'],
        ]);
        $tenantId = $this->context->tenantId();
        foreach ($data['months'] as $m) {
            $period = $m['period'].'-01';
            AssessmentService::ensureOpen($tenantId, Carbon::parse($period));
            $values = ['external_revenue_cents' => $m['external_revenue_cents'], 'payroll_cents' => $m['payroll_cents'], 'other_revenue_cents' => $m['other_revenue_cents'] ?? 0,
                'user_id' => Auth::id(), 'updated_at' => now()];
            if (DB::table('fiscal_monthly_inputs')->where('tenant_id', $tenantId)->where('period', $period)->update($values) === 0) {
                DB::table('fiscal_monthly_inputs')->insert($values + ['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'period' => $period, 'created_at' => now()]);
            }
        }

        return $this->inputs();
    }
}
