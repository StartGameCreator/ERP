<?php

namespace App\Modules\Fiscal\Services\Assessments;

use App\Modules\Tenants\Models\Tenant;
use Illuminate\Support\Carbon;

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
}
