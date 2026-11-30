<?php

namespace App\Modules\Finance\Services;

use App\Modules\Finance\Models\CashSession;
use App\Modules\Finance\Models\FinancialAccount;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Caixa do balcão: abrir registra o saldo do sistema; fechar compara o valor contado com o esperado
 * e lança a diferença (sobra ou quebra) para o saldo bater com o dinheiro na gaveta.
 */
class CashSessionService
{
    public function __construct(private CashBook $book) {}

    public function open(FinancialAccount $account, ?string $notes = null): CashSession
    {
        if ($account->type !== 'cash') {
            throw ValidationException::withMessages(['account_id' => 'Só contas do tipo caixa têm abertura e fechamento.']);
        }
        if (CashSession::query()->where('account_id', $account->id)->where('status', 'open')->exists()) {
            throw ValidationException::withMessages(['account_id' => 'Este caixa já está aberto.']);
        }

        return CashSession::create([
            'tenant_id' => $account->tenant_id, 'account_id' => $account->id, 'status' => 'open',
            'opening_balance_cents' => $account->balance(), 'opened_by' => Auth::id(), 'opened_at' => now(), 'notes' => $notes,
        ]);
    }

    public function close(CashSession $session, int $countedCents, ?string $notes = null): CashSession
    {
        if ($session->status !== 'open') {
            throw ValidationException::withMessages(['status' => 'Este caixa já foi fechado.']);
        }

        return DB::transaction(function () use ($session, $countedCents, $notes) {
            $account = $session->account;
            $expected = $account->balance();
            $difference = $countedCents - $expected;
            if ($difference !== 0) {
                $this->book->post($account, $difference > 0 ? 'in' : 'out', abs($difference), now()->toDateString(), 'cash_difference',
                    ($difference > 0 ? 'Sobra' : 'Quebra').' de caixa no fechamento',
                    ['category_id' => FinanceDefaults::categoryId($account->tenant_id, 'cash_difference')]);
            }
            $session->forceFill([
                'status' => 'closed', 'expected_cents' => $expected, 'counted_cents' => $countedCents, 'difference_cents' => $difference,
                'closed_by' => Auth::id(), 'closed_at' => now(), 'notes' => $notes ?? $session->notes,
            ])->save();

            return $session;
        });
    }
}
