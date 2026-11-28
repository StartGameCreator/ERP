<?php

namespace App\Modules\Fiscal\Support;

/**
 * Conferência do dígito verificador da Inscrição Estadual. Resultado é AVISO (não bloqueia o cadastro):
 * um algoritmo desatualizado nunca deve impedir uma IE válida. Implementadas: GO e DF.
 * Demais UFs: só formato (dígitos), até serem incluídas.
 */
final class StateRegistration
{
    /** @return array{checked: bool, valid: bool, message: ?string} */
    public static function check(string $uf, string $ie): array
    {
        if (mb_strtoupper($ie) === 'ISENTO') {
            return ['checked' => false, 'valid' => true, 'message' => null];
        }
        if (! ctype_digit($ie)) {
            return ['checked' => true, 'valid' => false, 'message' => 'A inscrição estadual deve ter só números (ou "ISENTO").'];
        }
        $valid = match ($uf) {
            'GO' => self::go($ie),
            'DF' => self::df($ie),
            default => null,
        };

        return match ($valid) {
            null => ['checked' => false, 'valid' => true, 'message' => null],
            true => ['checked' => true, 'valid' => true, 'message' => null],
            false => ['checked' => true, 'valid' => false, 'message' => "A inscrição estadual não confere com o dígito verificador de {$uf}. Confira o número."],
        };
    }

    /** GO: 9 dígitos; prefixo 10, 11, 15 ou 20–29; DV módulo 11 com pesos 9..2. */
    private static function go(string $ie): bool
    {
        if (strlen($ie) !== 9 || ! preg_match('/^(10|11|15|2\d)/', $ie)) {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < 8; $i++) {
            $sum += (int) $ie[$i] * (9 - $i);
        }
        $rest = $sum % 11;
        $base = (int) substr($ie, 0, 8);
        $dv = match (true) {
            $rest === 0 => 0,
            $rest === 1 => ($base >= 10103105 && $base <= 10119997) ? 1 : 0,
            default => 11 - $rest,
        };
        // Exceção conhecida: 11094402 aceita DV 0 ou 1.
        if ($base === 11094402) {
            return in_array((int) $ie[8], [0, 1], true);
        }

        return (int) $ie[8] === $dv;
    }

    /** DF: 13 dígitos iniciando por 07; dois DVs módulo 11 (pesos 4..2,9..2 e 5..2,9..2). */
    private static function df(string $ie): bool
    {
        if (strlen($ie) !== 13 || ! str_starts_with($ie, '07')) {
            return false;
        }
        $dv = function (string $digits, array $weights): int {
            $sum = 0;
            foreach ($weights as $i => $w) {
                $sum += (int) $digits[$i] * $w;
            }
            $rest = $sum % 11;

            return $rest < 2 ? 0 : 11 - $rest;
        };
        $d1 = $dv($ie, [4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]);
        $d2 = $dv(substr($ie, 0, 11).$d1, [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]);

        return (int) $ie[11] === $d1 && (int) $ie[12] === $d2;
    }
}
