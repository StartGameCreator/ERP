<?php

namespace App\Modules\Pos\Http\Controllers;

use App\Modules\Payments\Http\Controllers\ChargeController;
use App\Modules\Payments\Models\PaymentCharge;
use App\Modules\Payments\Services\ChargeService;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Pagamento online no caixa (10B): gera o Pix com QR ou manda o valor para a maquininha Point, consulta até o
 * cliente pagar (a tela consulta a cada poucos segundos) e cancela se o cliente desistir.
 */
class PosChargeController
{
    public function __construct(private ChargeService $charges, private TenantContext $context) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => ['required', 'uuid'],
            'method' => ['required', Rule::in(['pix', 'point'])],
            'amount_cents' => ['required', 'integer', 'min:1', 'max:99999999'],
            'terminal_id' => ['required_if:method,point', 'nullable', 'uuid'],
            'card_type' => ['nullable', Rule::in(['credit_card', 'debit_card'])],
            'installments' => ['nullable', 'integer', 'between:1,12'],
            'customer_document' => ['nullable', 'string', 'max:20'],
            'customer_name' => ['nullable', 'string', 'max:200'],
        ]);
        $branch = Branch::query()->findOrFail($data['branch_id']);
        $charge = $this->charges->forPos($this->context->tenantId(), $branch->id, $data['method'], $data['amount_cents'], $data['terminal_id'] ?? null,
            $data['card_type'] ?? 'credit_card', ($data['card_type'] ?? 'credit_card') === 'debit_card' ? 1 : (int) ($data['installments'] ?? 1),
            ['name' => $data['customer_name'] ?? null, 'document' => isset($data['customer_document']) ? preg_replace('/\D/', '', $data['customer_document']) : null]);

        return ApiResponse::success(ChargeController::present($charge), 201);
    }

    public function refresh(string $id): JsonResponse
    {
        return ApiResponse::success(ChargeController::present($this->charges->refresh($this->find($id))));
    }

    public function cancel(string $id): JsonResponse
    {
        return ApiResponse::success(ChargeController::present($this->charges->cancel($this->find($id))));
    }

    private function find(string $id): PaymentCharge
    {
        return PaymentCharge::query()->where('tenant_id', $this->context->tenantId())->where('payable_type', 'pos')->findOrFail($id);
    }
}
