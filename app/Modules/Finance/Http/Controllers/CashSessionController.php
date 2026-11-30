<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Modules\Finance\Models\CashSession;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\FinancialEntry;
use App\Modules\Finance\Services\CashSessionService;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Trade\Support\TradeRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Abertura e fechamento do caixa do balcão. */
class CashSessionController
{
    public function __construct(private CashSessionService $cash) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['account_id' => ['nullable', 'uuid']]);
        $sessions = CashSession::query()->with('account:id,name')->when($data['account_id'] ?? null, fn ($q, $v) => $q->where('account_id', $v))
            ->orderByDesc('opened_at')->limit(50)->get();

        return ApiResponse::success($sessions->map(self::present(...))->all());
    }

    public function open(Request $request): JsonResponse
    {
        $data = $request->validate(['account_id' => ['required', 'uuid', TradeRules::own('financial_accounts')], 'notes' => ['nullable', 'string', 'max:255']]);

        return ApiResponse::success(self::present($this->cash->open(FinancialAccount::findOrFail($data['account_id']), $data['notes'] ?? null)->load('account')), 201);
    }

    /** Resumo do caixa aberto: saldo esperado agora e o que entrou e saiu na sessão. */
    public function show(string $id): JsonResponse
    {
        $session = CashSession::with('account')->findOrFail($id);
        $entries = FinancialEntry::query()->where('cash_session_id', $session->id);

        return ApiResponse::success(self::present($session) + [
            'in_cents' => (int) (clone $entries)->where('direction', 'in')->sum('amount_cents'),
            'out_cents' => (int) (clone $entries)->where('direction', 'out')->sum('amount_cents'),
            'current_balance_cents' => $session->account->balance(),
        ]);
    }

    public function close(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['counted_cents' => ['required', 'integer'], 'notes' => ['nullable', 'string', 'max:255']]);

        return ApiResponse::success(self::present($this->cash->close(CashSession::findOrFail($id), $data['counted_cents'], $data['notes'] ?? null)->load('account')));
    }

    /** @return array<string,mixed> */
    public static function present(CashSession $s): array
    {
        return [
            'id' => $s->id, 'account' => ['id' => $s->account_id, 'name' => $s->account?->name], 'status' => $s->status,
            'opening_balance_cents' => $s->opening_balance_cents, 'opened_at' => $s->opened_at?->toIso8601String(),
            'expected_cents' => $s->expected_cents, 'counted_cents' => $s->counted_cents, 'difference_cents' => $s->difference_cents,
            'closed_at' => $s->closed_at?->toIso8601String(), 'notes' => $s->notes,
        ];
    }
}
