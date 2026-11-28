<?php

namespace App\Modules\MasterData\Http\Controllers;

use App\Modules\MasterData\Models\PaymentTerm;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** Condições de pagamento: dias de cada parcela, em ordem crescente (ex.: 30/60/90). */
class PaymentTermController extends SupportTableController
{
    protected function model(): string
    {
        return PaymentTerm::class;
    }

    protected function rules(?Model $record): array
    {
        return [
            'name' => ['required', 'string', 'max:60', Rule::unique('payment_terms', 'name')->where('tenant_id', app(TenantContext::class)->tenantId())->ignore($record?->getKey())],
            'installments' => ['required', 'array', 'min:1', 'max:48', function (string $attribute, mixed $value, \Closure $fail) {
                $days = array_values((array) $value);
                $sorted = $days;
                sort($sorted);
                if ($days !== $sorted || count($days) !== count(array_unique($days))) {
                    $fail('Informe os dias das parcelas em ordem crescente, sem repetir.');
                }
            }],
            'installments.*' => ['integer', 'between:0,3650'],
            'active' => ['boolean'],
        ];
    }

    protected function present(Model $record): array
    {
        return $record->only(['id', 'name', 'installments', 'active']);
    }
}
