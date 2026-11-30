<?php

namespace App\Modules\Fiscal\Services\Assessments;

use Illuminate\Support\Carbon;

/**
 * Vencimentos. Só fins de semana são considerados (feriados nacionais/locais: a conferir).
 * - DAS (Simples/MEI): dia 20 do mês seguinte; dia não útil → próximo dia útil (Res. CGSN 140/2018, art. 40).
 * - PIS/COFINS: dia 25 do mês seguinte; dia não útil → dia útil ANTERIOR (Lei 11.933/2009).
 * - IRPJ/CSLL trimestral (quota única): último dia útil do mês seguinte ao trimestre (Lei 9.430/1996, art. 5º).
 * - ICMS: dia configurado por UF (padrão 10 do mês seguinte; prazos variam por atividade — conferir no RCTE-GO/RICMS-DF).
 */
final class DueDates
{
    /** Dia de vencimento do ICMS próprio por UF (a conferir com o contador). */
    private const ICMS_DAY = ['GO' => 10, 'DF' => 10];

    public static function das(Carbon $period): Carbon
    {
        return self::forward($period->copy()->startOfMonth()->addMonth()->day(20));
    }

    public static function pisCofins(Carbon $period): Carbon
    {
        return self::backward($period->copy()->startOfMonth()->addMonth()->day(25));
    }

    public static function quarterly(Carbon $quarterStart): Carbon
    {
        return self::backward($quarterStart->copy()->addMonths(3)->endOfMonth()->startOfDay());
    }

    /** Último dia útil do mês informado. */
    public static function lastBusinessDay(Carbon $month): Carbon
    {
        return self::backward($month->copy()->endOfMonth()->startOfDay());
    }

    public static function icms(Carbon $period, ?string $uf): Carbon
    {
        return self::forward($period->copy()->startOfMonth()->addMonth()->day(self::ICMS_DAY[$uf] ?? 10));
    }

    /** ISS próprio: dia 10 do mês seguinte em Goiânia e no DF (conferir a lei de cada município); adia se não for dia útil. */
    public static function iss(Carbon $period): Carbon
    {
        return self::forward($period->copy()->startOfMonth()->addMonth()->day(10));
    }

    private static function forward(Carbon $date): Carbon
    {
        while ($date->isWeekend()) {
            $date->addDay();
        }

        return $date;
    }

    private static function backward(Carbon $date): Carbon
    {
        while ($date->isWeekend()) {
            $date->subDay();
        }

        return $date;
    }
}
