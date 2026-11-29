<?php

namespace App\Modules\Fiscal\Services\Assessments;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * PIS/COFINS cumulativo (Lucro Presumido), mensal: soma do PIS e da COFINS calculados nas vendas faturadas do mês
 * (já com o ICMS fora da base, se a empresa usa o Tema 69) − a parte das devoluções de venda do mês.
 * Receitas financeiras não entram no regime cumulativo (Lei 9.718/1998, art. 3º, com a Lei 12.973/2014).
 * DARF 8109 (PIS) e 2172 (COFINS); vencimento dia 25 do mês seguinte (antecipa se não for dia útil).
 */
final class PisCofinsAssessment
{
    /** @return array<string, mixed> */
    public static function cumulative(string $tenantId, Carbon $period): array
    {
        [$from, $to] = [$period->copy()->startOfMonth(), $period->copy()->endOfMonth()];
        $sums = DB::table('document_taxes as t')->join('sales_orders as o', 'o.id', '=', 't.document_id')
            ->where('t.document_type', 'sales_order')->where('o.tenant_id', $tenantId)->where('o.status', 'invoiced')->whereBetween('o.invoiced_at', [$from, $to])
            ->whereIn('t.tax', ['pis', 'cofins'])->groupBy('t.tax')->selectRaw('t.tax, sum(t.amount_cents) as amount, sum(t.base_cents) as base')->get()->keyBy('tax');
        $returns = ['pis' => 0, 'cofins' => 0];
        foreach (RevenueQuery::returns($tenantId, $from, $to) as $ret) {
            foreach (['pis', 'cofins'] as $tax) {
                $amount = (int) DB::table('document_taxes')->where('item_id', $ret['item_id'])->where('tax', $tax)->sum('amount_cents');
                $returns[$tax] += (int) round($amount * (float) $ret['fraction']);
            }
        }
        $pis = max(0, (int) ($sums['pis']->amount ?? 0) - $returns['pis']);
        $cofins = max(0, (int) ($sums['cofins']->amount ?? 0) - $returns['cofins']);
        $due = DueDates::pisCofins($period)->toDateString();
        $revenue = array_sum(array_column(RevenueQuery::lines($tenantId, $from, $to), 'cents'));
        $warnings = [];
        if ($revenue > 0 && ! isset($sums['pis'])) {
            $warnings[] = 'Há vendas no mês sem PIS/COFINS calculado (faturadas sem o módulo fiscal). Confira com o contador.';
        }

        return [
            'kind' => 'pis_cofins', 'label' => 'PIS/COFINS (cumulativo)', 'amount_cents' => $pis + $cofins, 'due_date' => $due,
            'guides' => array_values(array_filter([
                $pis > 0 ? ['code' => 'DARF 8109', 'label' => 'PIS', 'amount_cents' => $pis, 'due_date' => $due] : null,
                $cofins > 0 ? ['code' => 'DARF 2172', 'label' => 'COFINS', 'amount_cents' => $cofins, 'due_date' => $due] : null,
            ])),
            'errors' => [], 'warnings' => $warnings,
            'details' => ['revenue_cents' => $revenue, 'base_cents' => (int) ($sums['pis']->base ?? 0), 'pis_cents' => $pis, 'cofins_cents' => $cofins, 'returns' => $returns],
            'legal_act' => 'Lei 9.718/1998, arts. 2º, 3º e 8º; LC 70/1991; Lei 11.933/2009 (vencimento)',
        ];
    }
}
