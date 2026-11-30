<?php

namespace App\Modules\MasterData\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Código de barras GTIN-8/12/13/14 com dígito verificador válido. */
class Gtin implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! self::isValid((string) $value)) {
            $fail('Código de barras (GTIN) inválido.');
        }
    }

    public static function isValid(string $code): bool
    {
        if (! preg_match('/^(\d{8}|\d{12}|\d{13}|\d{14})$/', $code)) {
            return false;
        }
        $digits = array_map('intval', str_split($code));
        $check = array_pop($digits);
        $sum = 0;
        foreach (array_reverse($digits) as $i => $d) {
            $sum += $d * ($i % 2 === 0 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10 === $check;
    }
}
