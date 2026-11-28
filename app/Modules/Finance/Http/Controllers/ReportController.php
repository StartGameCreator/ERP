<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Modules\Finance\Services\CashFlowService;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** Fluxo de caixa e configurações de encargos por atraso. */
class ReportController
{
    public function __construct(private CashFlowService $flow, private TenantContext $context) {}

    public function cashFlow(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
            'group' => ['nullable', Rule::in(['day', 'week', 'month'])],
            'account_ids' => ['nullable', 'array'],
            'account_ids.*' => ['uuid'],
        ]);
        $from = Carbon::parse($data['from']);
        $to = Carbon::parse($data['to']);
        if ($from->diffInDays($to) > 731) {
            return ApiResponse::error('PERIOD_TOO_LONG', 'Escolha um período de até 2 anos.', 422);
        }

        return ApiResponse::success($this->flow->report($from, $to, $data['group'] ?? 'month', $data['account_ids'] ?? []));
    }

    public function settings(): JsonResponse
    {
        $tenant = $this->context->tenant();

        return ApiResponse::success(['interest_monthly_bp' => $tenant->fin_interest_monthly_bp, 'fine_bp' => $tenant->fin_fine_bp]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'interest_monthly_bp' => ['required', 'integer', 'min:0', 'max:1000'], // até 10% ao mês
            'fine_bp' => ['required', 'integer', 'min:0', 'max:2000'],
        ]);
        $this->context->tenant()->forceFill(['fin_interest_monthly_bp' => $data['interest_monthly_bp'], 'fin_fine_bp' => $data['fine_bp']])->save();

        return ApiResponse::success($data);
    }
}
