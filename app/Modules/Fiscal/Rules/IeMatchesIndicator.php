<?php

namespace App\Modules\Fiscal\Rules;

use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Coerência entre a IE e o indicador do destinatário (indIEDest da NF-e):
 * 1 = contribuinte → IE numérica obrigatória; 2 = isento → sem IE ou "ISENTO"; 9 = não contribuinte → livre.
 */
class IeMatchesIndicator implements DataAwareRule, ValidationRule
{
    /** Roda também quando a IE não foi enviada (contribuinte sem IE é justamente o erro). */
    public bool $implicit = true;

    /** @var array<string,mixed> */
    private array $data = [];

    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $indicator = (int) ($this->data['ie_indicator'] ?? 0);
        if ($indicator === 1 && ($value === null || $value === '' || $value === 'ISENTO')) {
            $fail('Contribuinte do ICMS precisa da inscrição estadual (numérica).');
        }
        if ($indicator === 2 && $value !== null && $value !== '' && $value !== 'ISENTO') {
            $fail('Para contribuinte isento, deixe a inscrição estadual vazia ou "ISENTO".');
        }
    }
}
