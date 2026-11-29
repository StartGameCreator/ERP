<?php

namespace App\Modules\Fiscal\Services\Assessments;

use App\Modules\Fiscal\Support\MeiCalculator;
use App\Modules\Fiscal\Support\SimplesCalculator;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * DAS do Simples Nacional e do MEI (Fase 9.6A).
 * Simples: receita do mês por anexo (revenda I, produção II, serviços III/IV/V), RBT12 (início de atividade: média ×
 * 12; 1º mês: receita × 12), alíquota efetiva pelas faixas e segregação da receita com ST.
 * MEI: DAS fixo pelo salário mínimo vigente e acompanhamento do limite anual.
 */
final class SimplesAssessment
{
    private const ANNEX = ['resale' => 'I', 'production' => 'II'];

    /** @return array<string, mixed> */
    public static function simples(Tenant $tenant, Carbon $period, array $annexes): array
    {
        $calculator = new SimplesCalculator;
        $history = self::history($tenant->id, $period);
        $payroll = MonthlyInputs::sum($tenant->id, $period->copy()->subMonths(12), $period->copy()->subMonth(), 'payroll_cents');
        $lines = RevenueQuery::lines($tenant->id, $period->copy()->startOfMonth(), $period->copy()->endOfMonth());
        $external = MonthlyInputs::month($tenant->id, $period)['external_revenue_cents'];
        $monthTotal = array_sum(array_column($lines, 'cents')) + $external;
        $active = $history['months_active'];
        $rbt12 = match (true) {
            $active >= 12 => $history['sum'],
            $active > 0 => intdiv($history['sum'] * 12, $active),
            default => $monthTotal * 12,
        };
        $service = $calculator->serviceAnnex($annexes, $payroll, $rbt12);
        $revenues = [];
        $warnings = [];
        foreach ($lines as $line) {
            $annex = self::ANNEX[$line['nature']] ?? $service['annex'];
            if ($annexes !== [] && ! in_array($annex, $annexes, true)) {
                $warnings[] = "Há receita do Anexo {$annex}, mas o perfil fiscal não informa esse anexo. Confira o enquadramento.";
            }
            $revenues[] = ['annex' => $annex, 'cents' => $line['cents'], 'st_substituted_cents' => $line['st_cents']];
        }
        if ($external > 0) {
            $revenues[] = ['annex' => $annexes[0] ?? 'I', 'cents' => $external, 'st_substituted_cents' => 0];
            $warnings[] = 'Inclui receita informada manualmente para o mês (fora do sistema), no Anexo '.($annexes[0] ?? 'I').'.';
        }
        $calc = $calculator->compute($rbt12, $revenues);
        $due = DueDates::das($period)->toDateString();

        return [
            'kind' => 'simples', 'label' => 'DAS — Simples Nacional', 'amount_cents' => $calc['das_cents'], 'due_date' => $due,
            'guides' => $calc['das_cents'] > 0 ? [['code' => 'DAS', 'label' => 'DAS Simples Nacional', 'amount_cents' => $calc['das_cents'], 'due_date' => $due]] : [],
            'errors' => [], 'warnings' => array_values(array_unique([...$calc['warnings'], ...$warnings])),
            'details' => [
                'rbt12_cents' => $rbt12, 'rbt12_method' => $active >= 12 ? 'sum' : ($active > 0 ? "average_{$active}_months" : 'first_month'),
                'history' => $history['months'], 'payroll12_cents' => $payroll, 'r_factor' => $service['r_factor'],
                'revenue_cents' => $calc['revenue_cents'], 'returns_cents' => RevenueQuery::returnsTotal($tenant->id, $period->copy()->startOfMonth(), $period->copy()->endOfMonth()),
                'annexes' => $calc['annexes'],
            ],
            'legal_act' => 'LC 123/2006, arts. 18 e 21; Anexos I a V (LC 155/2016)',
        ];
    }

    /** @return array<string, mixed> */
    public static function mei(Tenant $tenant, Carbon $period): array
    {
        $wage = DB::table('fiscal_parameters')->where('key', 'minimum_wage')->where('valid_from', '<=', $period->toDateString())->orderByDesc('valid_from')->first();
        $errors = [];
        if ($wage === null || Carbon::parse($wage->valid_from)->year !== $period->year) {
            $errors[] = 'Salário mínimo de '.$period->year.' não cadastrado (base do DAS-MEI). A plataforma precisa informá-lo em Regras fiscais → Parâmetros.';
        }
        $lines = RevenueQuery::lines($tenant->id, $period->copy()->startOfMonth(), $period->copy()->endOfMonth());
        $goods = collect($lines)->contains(fn ($l) => $l['nature'] !== 'service' && $l['cents'] > 0);
        $services = collect($lines)->contains(fn ($l) => $l['nature'] === 'service' && $l['cents'] > 0);
        $yearStart = $period->copy()->startOfYear();
        $yearRevenue = 0;
        $first = null;
        for ($m = $yearStart->copy(); $m->lessThanOrEqualTo($period); $m->addMonth()) {
            $value = self::monthTotal($tenant->id, $m);
            $yearRevenue += $value;
            $first ??= $value > 0 ? $m->copy() : null;
        }
        $hadPreviousYear = self::history($tenant->id, $yearStart)['months_active'] > 0;
        $months = $hadPreviousYear || $first === null ? 12 : 12 - $first->month + 1;
        $calc = MeiCalculator::compute($wage?->value ?? 0, ['goods' => $goods || ! $services, 'services' => $services], $yearRevenue, $months);
        $amount = $errors === [] ? $calc['das_cents'] : 0;
        $due = DueDates::das($period)->toDateString();

        return [
            'kind' => 'mei', 'label' => 'DAS-MEI', 'amount_cents' => $amount, 'due_date' => $due,
            'guides' => $amount > 0 ? [['code' => 'DAS-MEI', 'label' => 'DAS do MEI', 'amount_cents' => $amount, 'due_date' => $due]] : [],
            'errors' => $errors, 'warnings' => $calc['warnings'],
            'details' => ['revenue_cents' => array_sum(array_column($lines, 'cents'))] + array_diff_key($calc, array_flip(['warnings', 'das_cents', 'legal_act'])),
            'legal_act' => $calc['legal_act'],
        ];
    }

    private static function monthTotal(string $tenantId, Carbon $month): int
    {
        return array_sum(array_column(RevenueQuery::lines($tenantId, $month->copy()->startOfMonth(), $month->copy()->endOfMonth()), 'cents'))
            + MonthlyInputs::month($tenantId, $month)['external_revenue_cents'];
    }

    /** @return array{sum: int, months_active: int, months: list<array{period: string, cents: int}>} */
    private static function history(string $tenantId, Carbon $period): array
    {
        $months = [];
        $started = false;
        $active = 0;
        $sum = 0;
        for ($i = 12; $i >= 1; $i--) {
            $m = $period->copy()->subMonths($i);
            $value = self::monthTotal($tenantId, $m);
            $started = $started || $value > 0;
            $active += $started ? 1 : 0;
            $sum += $value;
            $months[] = ['period' => $m->format('Y-m'), 'cents' => $value];
        }

        return ['sum' => $sum, 'months_active' => $active, 'months' => $months];
    }
}
