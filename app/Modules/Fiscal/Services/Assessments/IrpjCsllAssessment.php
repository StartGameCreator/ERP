<?php

namespace App\Modules\Fiscal\Services\Assessments;

use App\Modules\Tenants\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * IRPJ e CSLL do Lucro Presumido, trimestral (Lei 9.249/1995, arts. 15 e 20; Lei 9.430/1996, arts. 1º e 25).
 *
 * Base do IRPJ = receita de mercadorias × presunção (8%) + receita de serviços × presunção (32%) + outras receitas (100%).
 * IRPJ = 15% da base + adicional de 10% sobre o que passar de R$ 60.000,00 no trimestre.
 * Base da CSLL = mercadorias × 12% + serviços × 32% + outras receitas; CSLL = 9%.
 * Percentuais ajustáveis pela empresa (ex.: transporte de carga 8%, revenda de combustível 1,6%).
 * DARF 2089 (IRPJ) e 2372 (CSLL), quota única no último dia útil do mês seguinte ao trimestre.
 */
final class IrpjCsllAssessment
{
    public const DEFAULT_PRESUMPTION = ['goods_irpj' => '8.00', 'goods_csll' => '12.00', 'services_irpj' => '32.00', 'services_csll' => '32.00'];

    private const ADDITIONAL_THRESHOLD_CENTS = 60_000_00; // R$ 20.000,00 por mês × 3

    public static function isQuarterEnd(Carbon $month): bool
    {
        return in_array($month->month, [3, 6, 9, 12], true);
    }

    /** @return array<string, mixed> */
    public static function presumido(Tenant $tenant, Carbon $quarterEnd): array
    {
        $start = $quarterEnd->copy()->startOfMonth()->subMonths(2);
        $end = $quarterEnd->copy()->endOfMonth();
        $p = array_merge(self::DEFAULT_PRESUMPTION, array_map('strval', $tenant->fiscal_presumption ?? []));
        $lines = RevenueQuery::lines($tenant->id, $start, $end);
        $goods = array_sum(array_map(fn ($l) => $l['nature'] === 'service' ? 0 : $l['cents'], $lines));
        $services = array_sum(array_map(fn ($l) => $l['nature'] === 'service' ? $l['cents'] : 0, $lines));
        $other = MonthlyInputs::sum($tenant->id, $start, $end, 'other_revenue_cents');

        $irpjBase = self::pct($goods, $p['goods_irpj']) + self::pct($services, $p['services_irpj']) + $other;
        $csllBase = self::pct($goods, $p['goods_csll']) + self::pct($services, $p['services_csll']) + $other;
        $irpj = self::pct($irpjBase, '15');
        $additional = self::pct(max(0, $irpjBase - self::ADDITIONAL_THRESHOLD_CENTS), '10');
        $csll = self::pct($csllBase, '9');
        $due = DueDates::quarterly($start)->toDateString();
        $quarter = intdiv($quarterEnd->month - 1, 3) + 1;

        return [
            'kind' => 'irpj_csll', 'label' => "IRPJ/CSLL — {$quarter}º trimestre de {$quarterEnd->year}", 'quarter_start' => $start->toDateString(),
            'amount_cents' => $irpj + $additional + $csll, 'due_date' => $due,
            'guides' => array_values(array_filter([
                $irpj + $additional > 0 ? ['code' => 'DARF 2089', 'label' => 'IRPJ (com adicional)', 'amount_cents' => $irpj + $additional, 'due_date' => $due] : null,
                $csll > 0 ? ['code' => 'DARF 2372', 'label' => 'CSLL', 'amount_cents' => $csll, 'due_date' => $due] : null,
            ])),
            'errors' => [], 'warnings' => $tenant->fiscal_presumption ? ['Percentuais de presunção ajustados pela empresa: conferir com o contador.'] : [],
            'details' => [
                'goods_revenue_cents' => $goods, 'services_revenue_cents' => $services, 'other_revenue_cents' => $other, 'presumption' => $p,
                'irpj_base_cents' => $irpjBase, 'irpj_cents' => $irpj, 'irpj_additional_cents' => $additional, 'csll_base_cents' => $csllBase, 'csll_cents' => $csll,
            ],
            'legal_act' => 'Lei 9.249/1995, arts. 15 e 20; Lei 9.430/1996, arts. 1º, 3º, 5º e 25',
        ];
    }

    private static function pct(int $cents, string $rate): int
    {
        return (int) bcadd(bcdiv(bcmul((string) $cents, $rate, 6), '100', 6), '0.5', 0);
    }

    /** IRPJ 15% + adicional de 10% sobre o que passar de R$ 20.000,00 × meses do período. @return array{irpj: int, additional: int} */
    private static function irpj(int $base, int $months): array
    {
        return ['irpj' => self::pct($base, '15'), 'additional' => self::pct(max(0, $base - 20_000_00 * $months), '10')];
    }

    /**
     * Lucro Real trimestral (Lei 9.430/1996, art. 1º): LALUR/LACS do trimestre com compensação de até 30%.
     * DARF 0220 (IRPJ) e 6012 (CSLL); quota única no último dia útil do mês seguinte.
     *
     * @return array<string, mixed>
     */
    public static function realQuarterly(Tenant $tenant, Carbon $quarterEnd): array
    {
        $start = $quarterEnd->copy()->startOfMonth()->subMonths(2);
        $a = LalurBook::partA($tenant->id, $start, $quarterEnd);
        $b = LalurBook::partBBefore($tenant->id, $start);
        $irpjResult = LalurBook::result($a['irpj'], $b['irpj']);
        $csllResult = LalurBook::result($a['csll'], $b['csll']);
        $irpj = self::irpj($irpjResult['taxable_cents'], 3);
        $csll = self::pct($csllResult['taxable_cents'], '9');
        $due = DueDates::quarterly($start)->toDateString();
        $quarter = intdiv($quarterEnd->month - 1, 3) + 1;

        return [
            'kind' => 'irpj_csll', 'label' => "IRPJ/CSLL (Lucro Real) — {$quarter}º trimestre de {$quarterEnd->year}", 'quarter_start' => $start->toDateString(),
            'amount_cents' => $irpj['irpj'] + $irpj['additional'] + $csll, 'due_date' => $due,
            'guides' => array_values(array_filter([
                $irpj['irpj'] + $irpj['additional'] > 0 ? ['code' => 'DARF 0220', 'label' => 'IRPJ (com adicional)', 'amount_cents' => $irpj['irpj'] + $irpj['additional'], 'due_date' => $due] : null,
                $csll > 0 ? ['code' => 'DARF 6012', 'label' => 'CSLL', 'amount_cents' => $csll, 'due_date' => $due] : null,
            ])),
            'errors' => $a['has_profit'] ? [] : ['Informe o lucro contábil do trimestre (antes do IR/CSLL) no LALUR/LACS.'],
            'warnings' => [],
            'details' => ['method' => 'quarterly', 'part_a' => $a, 'part_b_before' => $b, 'irpj_result' => $irpjResult, 'csll_result' => $csllResult,
                'irpj_cents' => $irpj['irpj'], 'irpj_additional_cents' => $irpj['additional'], 'csll_cents' => $csll,
                'part_b_next' => ['irpj' => $irpjResult['balance_next_cents'], 'csll' => $csllResult['balance_next_cents']]],
            'legal_act' => 'Lei 9.430/1996, arts. 1º e 3º; Lei 9.249/1995; Lei 9.065/1995, art. 15 (compensação 30%)',
        ];
    }

    /**
     * Lucro Real anual — estimativa mensal (Lei 9.430/1996, art. 2º).
     * Receita bruta: base presumida do mês (8%/32% IRPJ; 12%/32% CSLL) + outras receitas; adicional acima de R$ 20 mil.
     * Balancete de suspensão/redução (Lei 8.981/1995, art. 35): IR/CSLL devidos no acumulado do ano pelo LALUR/LACS −
     * estimativas já pagas; paga-se o menor entre isso e a estimativa pela receita (zero = suspensão).
     * DARF 2362 (IRPJ) e 2484 (CSLL); último dia útil do mês seguinte. Em dezembro, prévia do ajuste anual.
     *
     * @return array<string, mixed>
     */
    public static function realEstimate(Tenant $tenant, Carbon $month, string $method): array
    {
        $month = $month->copy()->startOfMonth();
        $byRevenue = self::revenueEstimate($tenant, $month);
        $details = ['method' => $method, 'revenue_estimate' => $byRevenue];
        $irpjDue = $byRevenue['irpj_cents'] + $byRevenue['irpj_additional_cents'];
        $csllDue = $byRevenue['csll_cents'];
        $errors = [];
        $warnings = [];
        $yearStart = $month->copy()->startOfYear();
        $balance = self::accumulated($tenant, $yearStart, $month);
        if ($method === 'balance') {
            if (! $balance['has_profit']) {
                $errors[] = 'Informe o lucro contábil acumulado (balancete) no LALUR/LACS para usar a suspensão/redução.';
            }
            $irpjDue = max(0, min($irpjDue, $balance['irpj_due_cents'] - $balance['irpj_paid_cents']));
            $csllDue = max(0, min($csllDue, $balance['csll_due_cents'] - $balance['csll_paid_cents']));
            $details['balance'] = $balance;
            if ($irpjDue + $csllDue === 0) {
                $warnings[] = 'Balancete de suspensão: no acumulado do ano o imposto devido já está pago — estimativa do mês suspensa. Guarde o balancete transcrito no LALUR.';
            }
        }
        if ($month->month === 12) {
            $details['annual_adjustment'] = [
                'irpj_cents' => $balance['irpj_due_cents'] - $balance['irpj_paid_cents'] - $irpjDue,
                'csll_cents' => $balance['csll_due_cents'] - $balance['csll_paid_cents'] - $csllDue,
                'due_date' => DueDates::lastBusinessDay(Carbon::create($month->year + 1, 3, 1))->toDateString(),
            ];
            $warnings[] = 'Dezembro: prévia do ajuste anual (positivo = saldo a pagar até o fim de março, DARF 2430/6773; negativo = saldo a compensar). Conferir com o contador.';
            $details['part_b_next'] = ['irpj' => $balance['irpj_result']['balance_next_cents'], 'csll' => $balance['csll_result']['balance_next_cents']];
        }
        $due = DueDates::lastBusinessDay($month->copy()->addMonth())->toDateString(); // último dia útil do mês seguinte
        $details += ['irpj_due_cents' => $irpjDue, 'csll_due_cents' => $csllDue];

        return [
            'kind' => 'irpj_csll_estimate', 'label' => 'IRPJ/CSLL — estimativa de '.$month->format('m/Y').($method === 'balance' ? ' (balancete)' : ' (receita bruta)'),
            'amount_cents' => $errors === [] ? $irpjDue + $csllDue : 0, 'due_date' => $due,
            'guides' => $errors !== [] ? [] : array_values(array_filter([
                $irpjDue > 0 ? ['code' => 'DARF 2362', 'label' => 'IRPJ estimativa', 'amount_cents' => $irpjDue, 'due_date' => $due] : null,
                $csllDue > 0 ? ['code' => 'DARF 2484', 'label' => 'CSLL estimativa', 'amount_cents' => $csllDue, 'due_date' => $due] : null,
            ])),
            'errors' => $errors, 'warnings' => $warnings, 'details' => $details,
            'legal_act' => 'Lei 9.430/1996, arts. 2º e 6º; Lei 8.981/1995, art. 35; Lei 9.065/1995, art. 15',
        ];
    }

    /** @return array<string, int> */
    private static function revenueEstimate(Tenant $tenant, Carbon $month): array
    {
        $lines = RevenueQuery::lines($tenant->id, $month->copy()->startOfMonth(), $month->copy()->endOfMonth());
        $goods = array_sum(array_map(fn ($l) => $l['nature'] === 'service' ? 0 : $l['cents'], $lines));
        $services = array_sum(array_map(fn ($l) => $l['nature'] === 'service' ? $l['cents'] : 0, $lines));
        $other = MonthlyInputs::month($tenant->id, $month)['other_revenue_cents'];
        $p = array_merge(self::DEFAULT_PRESUMPTION, array_map('strval', $tenant->fiscal_presumption ?? []));
        $irpjBase = self::pct($goods, $p['goods_irpj']) + self::pct($services, $p['services_irpj']) + $other;
        $csllBase = self::pct($goods, $p['goods_csll']) + self::pct($services, $p['services_csll']) + $other;
        $irpj = self::irpj($irpjBase, 1);

        return ['goods_revenue_cents' => $goods, 'services_revenue_cents' => $services, 'other_revenue_cents' => $other, 'irpj_base_cents' => $irpjBase,
            'irpj_cents' => $irpj['irpj'], 'irpj_additional_cents' => $irpj['additional'], 'csll_base_cents' => $csllBase, 'csll_cents' => self::pct($csllBase, '9')];
    }

    /** IR/CSLL devidos no acumulado do ano (balancete) e estimativas já pagas (meses anteriores fechados). @return array<string, mixed> */
    private static function accumulated(Tenant $tenant, Carbon $yearStart, Carbon $month): array
    {
        $a = LalurBook::partA($tenant->id, $yearStart, $month);
        $b = LalurBook::partBBefore($tenant->id, $yearStart);
        $irpjResult = LalurBook::result($a['irpj'], $b['irpj']);
        $csllResult = LalurBook::result($a['csll'], $b['csll']);
        $irpj = self::irpj($irpjResult['taxable_cents'], $month->month);
        $paid = DB::table('tax_assessments')->where('tenant_id', $tenant->id)->where('kind', 'irpj_csll_estimate')->where('status', 'closed')
            ->whereBetween('period', [$yearStart->toDateString(), $month->copy()->subMonth()->toDateString()])->pluck('result')
            ->map(fn ($r) => json_decode((string) $r, true)['details'] ?? []);

        return ['has_profit' => $a['has_profit'], 'part_a' => $a, 'irpj_result' => $irpjResult, 'csll_result' => $csllResult,
            'irpj_due_cents' => $irpj['irpj'] + $irpj['additional'], 'csll_due_cents' => self::pct($csllResult['taxable_cents'], '9'),
            'irpj_paid_cents' => (int) $paid->sum('irpj_due_cents'), 'csll_paid_cents' => (int) $paid->sum('csll_due_cents')];
    }
}
