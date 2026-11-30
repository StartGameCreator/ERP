<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Modules\Payments\Models\PaymentAccount;
use App\Modules\Payments\Services\PaymentAccountService;
use App\Modules\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Conta de recebimento (Mercado Pago) de quem está logado: empresa, revendedor ou plataforma. */
class PaymentAccountController
{
    public function __construct(private PaymentAccountService $accounts) {}

    public function show(): JsonResponse
    {
        return ApiResponse::success(['account' => PaymentAccountService::present($this->accounts->current()), 'methods' => PaymentAccount::METHODS,
            'owner' => $this->accounts->owner()['tenant_id'] !== null ? 'tenant' : ($this->accounts->owner()['reseller_id'] !== null ? 'reseller' : 'platform')]);
    }

    public function update(Request $request): JsonResponse
    {
        $tenantId = $this->accounts->owner()['tenant_id'];
        $data = $request->validate([
            'environment' => ['required', Rule::in(['sandbox', 'production'])],
            'access_token' => ['nullable', 'string', 'max:300'],
            'public_key' => ['nullable', 'string', 'max:120'],
            'webhook_secret' => ['nullable', 'string', 'max:300'],
            'financial_account_id' => $tenantId !== null ? ['nullable', 'uuid', Rule::exists('financial_accounts', 'id')->where('tenant_id', $tenantId)] : ['prohibited'],
            'methods' => ['required', 'array', 'min:1'],
            'methods.*' => ['distinct', Rule::in(array_keys(PaymentAccount::METHODS))],
            'boleto_days' => ['required', 'integer', 'between:1,60'],
            'pix_minutes' => ['required', 'integer', 'between:30,43200'],
            'active' => ['boolean'],
        ], ['methods.min' => 'Habilite ao menos um meio de pagamento.']);
        if (isset($data['access_token']) && $data['environment'] === 'production' && str_starts_with($data['access_token'], 'TEST-')) {
            throw ValidationException::withMessages(['access_token' => 'Este é um access token de teste (TEST-…): use o ambiente de testes (sandbox).']);
        }
        $account = $this->accounts->check($this->accounts->save($data));

        return ApiResponse::success(['account' => PaymentAccountService::present($account), 'methods' => PaymentAccount::METHODS]);
    }

    public function check(): JsonResponse
    {
        $account = $this->accounts->current() ?? throw ValidationException::withMessages(['account' => 'Configure a conta de recebimento primeiro.']);

        return ApiResponse::success(['account' => PaymentAccountService::present($this->accounts->check($account)), 'methods' => PaymentAccount::METHODS]);
    }
}
