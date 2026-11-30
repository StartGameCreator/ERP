<?php

namespace App\Modules\MasterData\Http\Controllers;

use App\Modules\MasterData\Models\PaymentMethod;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

class PaymentMethodController extends SupportTableController
{
    public const TYPES = ['cash', 'pix', 'credit_card', 'debit_card', 'boleto', 'transfer', 'other'];

    protected function model(): string
    {
        return PaymentMethod::class;
    }

    protected function rules(?Model $record): array
    {
        return [
            'name' => ['required', 'string', 'max:60', Rule::unique('payment_methods', 'name')->where('tenant_id', app(TenantContext::class)->tenantId())->ignore($record?->getKey())],
            'type' => ['required', Rule::in(self::TYPES)],
            'active' => ['boolean'],
        ];
    }

    protected function present(Model $record): array
    {
        return $record->only(['id', 'name', 'type', 'active']);
    }
}
