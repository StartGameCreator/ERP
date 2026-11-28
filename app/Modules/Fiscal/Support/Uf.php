<?php

namespace App\Modules\Fiscal\Support;

/** Unidades da Federação e regiões (para as alíquotas interestaduais de ICMS). */
final class Uf
{
    public const REGIONS = [
        'N' => ['AC', 'AM', 'AP', 'PA', 'RO', 'RR', 'TO'],
        'NE' => ['AL', 'BA', 'CE', 'MA', 'PB', 'PE', 'PI', 'RN', 'SE'],
        'CO' => ['DF', 'GO', 'MT', 'MS'],
        'SE' => ['ES', 'MG', 'RJ', 'SP'],
        'S' => ['PR', 'RS', 'SC'],
    ];

    /** @return array<int,string> */
    public static function all(): array
    {
        return array_merge(...array_values(self::REGIONS));
    }

    public static function isValid(?string $uf): bool
    {
        return $uf !== null && in_array($uf, self::all(), true);
    }

    /**
     * Alíquota interestadual de ICMS (Resolução do Senado nº 22/1989):
     * 7% nas saídas das regiões Sul e Sudeste (exceto ES) para Norte, Nordeste, Centro-Oeste e ES;
     * 12% nas demais operações interestaduais.
     */
    public static function interstateRate(string $origin, string $destination): string
    {
        $southSoutheastExceptEs = array_merge(self::REGIONS['S'], ['MG', 'RJ', 'SP']);
        $toLowerRate = array_merge(self::REGIONS['N'], self::REGIONS['NE'], self::REGIONS['CO'], ['ES']);

        return in_array($origin, $southSoutheastExceptEs, true) && in_array($destination, $toLowerRate, true) ? '7.0000' : '12.0000';
    }

    /**
     * Origens da mercadoria sujeitas aos 4% interestaduais (Resolução do Senado nº 13/2012):
     * 1 e 2 (estrangeira) e 3 e 8 (nacional com conteúdo de importação > 40% / > 70%).
     * Ficam fora: 6 e 7 (estrangeira sem similar nacional, lista CAMEX) e 0, 4, 5.
     */
    public const IMPORTED_ORIGINS = [1, 2, 3, 8];
}
