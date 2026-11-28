<?php

namespace App\Modules\MasterData\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** CPF (11 dígitos) ou CNPJ (14 dígitos) com dígitos verificadores válidos. Espera só dígitos. */
class BrazilianDocument implements ValidationRule
{
    public function __construct(private ?string $kind = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $digits = (string) $value;
        $valid = match (true) {
            strlen($digits) === 11 && $this->kind !== 'company' => self::isCpf($digits),
            strlen($digits) === 14 && $this->kind !== 'individual' => self::isCnpj($digits),
            default => false,
        };
        if (! $valid) {
            $fail(match ($this->kind) {
                'individual' => 'CPF inválido.',
                'company' => 'CNPJ inválido.',
                default => 'CPF/CNPJ inválido.',
            });
        }
    }

    public static function isCpf(string $cpf): bool
    {
        if (! preg_match('/^\d{11}$/', $cpf) || preg_match('/^(\d)\1{10}$/', $cpf)) {
            return false;
        }
        for ($t = 9; $t < 11; $t++) {
            $sum = 0;
            for ($i = 0; $i < $t; $i++) {
                $sum += (int) $cpf[$i] * (($t + 1) - $i);
            }
            if ((int) $cpf[$t] !== ((10 * $sum) % 11) % 10) {
                return false;
            }
        }

        return true;
    }

    public static function isCnpj(string $cnpj): bool
    {
        if (! preg_match('/^\d{14}$/', $cnpj) || preg_match('/^(\d)\1{13}$/', $cnpj)) {
            return false;
        }
        foreach ([12, 13] as $length) {
            $weights = $length === 12 ? [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2] : [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];
            $sum = 0;
            for ($i = 0; $i < $length; $i++) {
                $sum += (int) $cnpj[$i] * $weights[$i];
            }
            $digit = $sum % 11 < 2 ? 0 : 11 - $sum % 11;
            if ((int) $cnpj[$length] !== $digit) {
                return false;
            }
        }

        return true;
    }
}
