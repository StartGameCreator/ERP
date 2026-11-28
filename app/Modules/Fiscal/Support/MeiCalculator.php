<?php

namespace App\Modules\Fiscal\Support;

/**
 * DAS do MEI e acompanhamento do limite de faturamento (puro, sem banco). LC 123/2006, art. 18-A.
 *
 * DAS fixo do mês = 5% do salário mínimo (INSS) + R$ 1,00 de ICMS se vende mercadorias + R$ 5,00 de ISS se presta serviços.
 * Limite: R$ 81.000,00 por ano — no ano de início, R$ 6.750,00 por mês de atividade. Até 20% acima: continua MEI e paga
 * DAS complementar sobre o excesso em janeiro; acima de 20%: desenquadramento retroativo ao início do ano.
 */
final class MeiCalculator
{
    /**
     * @param  array{goods: bool, services: bool}  $activities  o que a empresa vendeu (ou faz)
     * @return array<string, mixed>
     */
    public static function compute(int $minimumWageCents, array $activities, int $yearRevenueCents, int $monthsInYear, ?array $table = null): array
    {
        $mei = ($table ?? require app_path('Modules/Fiscal/Data/simples.php'))['mei'];
        $inss = (int) bcadd(bcdiv(bcmul((string) $minimumWageCents, $mei['inss_pct'], 6), '100', 6), '0.5', 0);
        $icms = $activities['goods'] ? $mei['icms_cents'] : 0;
        $iss = $activities['services'] ? $mei['iss_cents'] : 0;
        $limit = $monthsInYear >= 12 ? $mei['annual_limit_cents'] : $mei['monthly_limit_cents'] * max(1, $monthsInYear);
        $tolerance = (int) round($limit * (1 + (float) $mei['tolerance_pct'] / 100));
        $usage = $limit > 0 ? round($yearRevenueCents / $limit * 100, 1) : 0.0;

        $status = match (true) {
            $yearRevenueCents > $tolerance => 'exceeded_over_20',
            $yearRevenueCents > $limit => 'exceeded_up_to_20',
            $usage >= 80 => 'warning',
            default => 'ok',
        };
        $message = match ($status) {
            'exceeded_over_20' => 'Faturamento do ano passou mais de 20% do limite: desenquadramento do MEI retroativo a janeiro. Procure o contador.',
            'exceeded_up_to_20' => 'Faturamento do ano passou do limite (até 20%): continua MEI, mas o excesso paga DAS complementar. Procure o contador.',
            'warning' => 'Faturamento do ano já passou de 80% do limite do MEI.',
            default => null,
        };

        return [
            'das_cents' => $inss + $icms + $iss,
            'components' => ['inss_cents' => $inss, 'icms_cents' => $icms, 'iss_cents' => $iss],
            'minimum_wage_cents' => $minimumWageCents,
            'year_revenue_cents' => $yearRevenueCents,
            'limit_cents' => $limit,
            'limit_usage_pct' => $usage,
            'limit_status' => $status,
            'warnings' => $message ? [$message] : [],
            'legal_act' => $mei['legal_act'],
        ];
    }
}
