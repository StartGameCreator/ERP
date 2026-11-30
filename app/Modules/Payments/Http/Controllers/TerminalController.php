<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Modules\Payments\Gateways\GatewayRejected;
use App\Modules\Payments\Gateways\GatewayUnavailable;
use App\Modules\Payments\Gateways\PaymentGateway;
use App\Modules\Payments\Models\PaymentAccount;
use App\Modules\Payments\Models\PaymentTerminal;
use App\Modules\Payments\Services\PaymentAccountService;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Maquininhas Mercado Pago Point da empresa: as que a conta tem no Mercado Pago e a filial (PDV) de cada uma.
 * A maquininha precisa estar no modo "PDV" (integrado) no Mercado Pago para receber cobranças do sistema.
 */
class TerminalController
{
    public function __construct(private TenantContext $context, private PaymentGateway $gateway) {}

    public function index(): JsonResponse
    {
        $account = $this->account();
        $saved = PaymentTerminal::query()->where('account_id', $account->id)->orderBy('name')->get();
        try {
            $devices = $this->gateway->pointDevices($account);
            $error = null;
        } catch (GatewayUnavailable|GatewayRejected $e) {
            [$devices, $error] = [[], $e->getMessage()];
        }

        return ApiResponse::success([
            'terminals' => $saved->map(fn (PaymentTerminal $t) => $t->only(['id', 'branch_id', 'device_id', 'name', 'active']))->all(),
            'devices' => array_map(fn ($d) => $d + ['linked' => $saved->contains('device_id', $d['id'])], $devices),
            'devices_error' => $error,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $account = $this->account();
        $data = $request->validate([
            'device_id' => ['required', 'string', 'max:120', Rule::unique('payment_terminals', 'device_id')->where('account_id', $account->id)],
            'branch_id' => ['required', 'uuid', Rule::exists('branches', 'id')->where('tenant_id', $this->context->tenantId())],
            'name' => ['required', 'string', 'max:80'],
        ], ['device_id.unique' => 'Esta maquininha já está cadastrada.']);
        $terminal = PaymentTerminal::create($data + ['tenant_id' => $this->context->tenantId(), 'account_id' => $account->id, 'active' => true]);

        return ApiResponse::success($terminal->only(['id', 'branch_id', 'device_id', 'name', 'active']), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $terminal = PaymentTerminal::query()->where('account_id', $this->account()->id)->findOrFail($id);
        $terminal->update($request->validate([
            'branch_id' => ['sometimes', 'uuid', Rule::exists('branches', 'id')->where('tenant_id', $this->context->tenantId())],
            'name' => ['sometimes', 'string', 'max:80'],
            'active' => ['sometimes', 'boolean'],
        ]));

        return ApiResponse::success($terminal->only(['id', 'branch_id', 'device_id', 'name', 'active']));
    }

    private function account(): PaymentAccount
    {
        return PaymentAccountService::of($this->context->tenantId(), null)
            ?? throw ValidationException::withMessages(['account' => 'Configure a conta Mercado Pago em Pagamentos primeiro.']);
    }
}
