<?php

namespace App\Modules\Fiscal\Services\Assessments;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Valores informados por mês: receita fora do sistema (RBT12), folha (fator "r") e outras receitas (IRPJ/CSLL). */
final class MonthlyInputs
{
    /** @return array{external_revenue_cents: int, payroll_cents: int, other_revenue_cents: int} */
    public static function month(string $tenantId, Carbon $month): array
    {
        $row = DB::table('fiscal_monthly_inputs')->where('tenant_id', $tenantId)->where('period', $month->copy()->startOfMonth()->toDateString())->first();

        return ['external_revenue_cents' => (int) ($row->external_revenue_cents ?? 0), 'payroll_cents' => (int) ($row->payroll_cents ?? 0), 'other_revenue_cents' => (int) ($row->other_revenue_cents ?? 0)];
    }

    public static function sum(string $tenantId, Carbon $from, Carbon $to, string $field): int
    {
        return (int) DB::table('fiscal_monthly_inputs')->where('tenant_id', $tenantId)
            ->whereBetween('period', [$from->copy()->startOfMonth()->toDateString(), $to->copy()->startOfMonth()->toDateString()])->sum($field);
    }
}
