<?php

namespace App\Modules\Inventory\Services;

use Illuminate\Validation\ValidationException;

/** Quantidades em texto com 3 casas (bcmath): sem erros de arredondamento de ponto flutuante. */
final class Quantity
{
    /** Normaliza e confere as casas decimais permitidas pela unidade do produto. */
    public static function of(mixed $value, int $unitDecimals, string $field = 'quantity'): string
    {
        $text = str_replace(',', '.', trim((string) $value));
        if (! preg_match('/^\d+(\.\d+)?$/', $text)) {
            throw ValidationException::withMessages([$field => 'Quantidade inválida.']);
        }
        $decimals = str_contains($text, '.') ? strlen(rtrim(explode('.', $text)[1], '0')) : 0;
        if ($decimals > $unitDecimals) {
            throw ValidationException::withMessages([$field => $unitDecimals === 0
                ? 'Esta unidade só aceita quantidades inteiras.'
                : "Esta unidade aceita até {$unitDecimals} casa(s) decimal(is)."]);
        }

        return bcadd($text, '0', 3);
    }

    public static function isPositive(string $qty): bool
    {
        return bccomp($qty, '0', 3) === 1;
    }

    /** quantidade × valor unitário em centavos, arredondado ao centavo. */
    public static function times(string $qty, int $unitCents): int
    {
        return (int) round((float) bcmul($qty, (string) $unitCents, 3));
    }
}
