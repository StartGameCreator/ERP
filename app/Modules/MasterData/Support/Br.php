<?php

namespace App\Modules\MasterData\Support;

/** Utilidades de dados brasileiros. */
final class Br
{
    public const UF = ['AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG', 'PA', 'PB', 'PR', 'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO'];

    public static function digits(mixed $value): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $value);

        return $digits === '' ? null : $digits;
    }

    /** "1.234,56" | "1234.56" | "12" → centavos; vazio → null; inválido → false. */
    public static function moneyToCents(mixed $value): int|false|null
    {
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }
        $text = str_contains($text, ',') ? str_replace(['.', ','], ['', '.'], $text) : $text;
        if (! preg_match('/^\d+(\.\d{1,2})?$/', $text)) {
            return false;
        }

        return (int) round(((float) $text) * 100);
    }
}
