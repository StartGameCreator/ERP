<?php

namespace App\Modules\Fiscal\Services\Assessments;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * LALUR (IRPJ) e LACS (CSLL).
 * Parte A: lucro contábil antes do IR/CSLL + adições − exclusões, por período (lançados pelo contador).
 * Parte B: prejuízo fiscal (IRPJ) e base negativa (CSLL) a compensar — saldo inicial lançado ("part_b_opening") e,
 * depois, o saldo deixado pela última apuração fechada.
 * Compensação limitada a 30% do lucro ajustado do período (Lei 9.065/1995, art. 15; Lei 8.981/1995, art. 42).
 */
final class LalurBook
{
    public const COMPENSATION_LIMIT = '0.30';

    /** @return array{irpj: array{profit: int, additions: int, exclusions: int}, csll: array{profit: int, additions: int, exclusions: int}, has_profit: bool} */
    public static function partA(string $tenantId, Carbon $from, Carbon $to): array
    {
        $rows = DB::table('lalur_entries')->where('tenant_id', $tenantId)
            ->whereBetween('period', [$from->copy()->startOfMonth()->toDateString(), $to->copy()->startOfMonth()->toDateString()])
            ->whereIn('kind', ['accounting_profit', 'addition', 'exclusion'])->get();
        $out = ['irpj' => ['profit' => 0, 'additions' => 0, 'exclusions' => 0], 'csll' => ['profit' => 0, 'additions' => 0, 'exclusions' => 0], 'has_profit' => false];
        foreach ($rows as $r) {
            $key = ['accounting_profit' => 'profit', 'addition' => 'additions', 'exclusion' => 'exclusions'][$r->kind];
            foreach ($r->applies_to === 'both' ? ['irpj', 'csll'] : [$r->applies_to] as $tax) {
                $out[$tax][$key] += (int) $r->amount_cents;
            }
            $out['has_profit'] = $out['has_profit'] || $r->kind === 'accounting_profit';
        }

        return $out;
    }

    /** Saldo da parte B antes do período. @return array{irpj: int, csll: int} */
    public static function partBBefore(string $tenantId, Carbon $periodStart): array
    {
        $last = DB::table('tax_assessments')->where('tenant_id', $tenantId)->whereIn('kind', ['irpj_csll', 'irpj_csll_estimate'])->where('status', 'closed')
            ->where('period', '<', $periodStart->toDateString())->orderByDesc('period')->get()
            ->map(fn ($r) => json_decode((string) $r->result, true)['details']['part_b_next'] ?? null)->filter()->first();
        if ($last !== null) {
            return ['irpj' => (int) $last['irpj'], 'csll' => (int) $last['csll']];
        }
        $opening = DB::table('lalur_entries')->where('tenant_id', $tenantId)->where('kind', 'part_b_opening')->where('period', '<=', $periodStart->toDateString())->get();

        return [
            'irpj' => (int) $opening->whereIn('applies_to', ['irpj', 'both'])->sum('amount_cents'),
            'csll' => (int) $opening->whereIn('applies_to', ['csll', 'both'])->sum('amount_cents'),
        ];
    }

    /**
     * Lucro real / base da CSLL do período, com compensação limitada a 30%.
     *
     * @param  array{profit: int, additions: int, exclusions: int}  $a
     * @return array{adjusted_cents: int, compensated_cents: int, taxable_cents: int, balance_next_cents: int}
     */
    public static function result(array $a, int $balance): array
    {
        $adjusted = $a['profit'] + $a['additions'] - $a['exclusions'];
        if ($adjusted <= 0) {
            return ['adjusted_cents' => $adjusted, 'compensated_cents' => 0, 'taxable_cents' => 0, 'balance_next_cents' => $balance - $adjusted];
        }
        $compensated = min($balance, intdiv($adjusted * 30, 100));

        return ['adjusted_cents' => $adjusted, 'compensated_cents' => $compensated, 'taxable_cents' => $adjusted - $compensated, 'balance_next_cents' => $balance - $compensated];
    }
}
