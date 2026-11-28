<?php

namespace App\Modules\Finance\Services;

use App\Modules\Finance\Models\CashSession;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\FinancialEntry;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Única porta de lançamento em conta. Conta do tipo caixa só movimenta com caixa aberto
 * (o lançamento fica ligado à sessão). Lançamentos não se apagam; o estorno é outro lançamento.
 */
class CashBook
{
    /** @param  array<string,mixed>  $attributes  title_id, category_id, transfer_id, reverses_entry_id… */
    public function post(FinancialAccount $account, string $direction, int $amountCents, string $date, string $origin, string $description, array $attributes = []): FinancialEntry
    {
        if (! $account->active) {
            throw ValidationException::withMessages(['account_id' => "A conta \"{$account->name}\" está inativa."]);
        }
        if ($amountCents <= 0) {
            throw ValidationException::withMessages(['amount_cents' => 'O valor deve ser maior que zero.']);
        }

        return FinancialEntry::create($attributes + [
            'tenant_id' => $account->tenant_id,
            'account_id' => $account->id,
            'direction' => $direction,
            'amount_cents' => $amountCents,
            'entry_date' => $date,
            'origin' => $origin,
            'description' => mb_substr($description, 0, 200),
            'cash_session_id' => $this->sessionFor($account),
            'user_id' => Auth::id(),
        ]);
    }

    /** Estorna um lançamento (lançamento inverso, mesma conta, data informada). */
    public function reverse(FinancialEntry $entry, string $date, string $description): FinancialEntry
    {
        return $this->post($entry->account, $entry->direction === 'in' ? 'out' : 'in', $entry->amount_cents, $date, 'reversal', $description, [
            'category_id' => $entry->category_id, 'title_id' => $entry->title_id, 'reverses_entry_id' => $entry->id,
        ]);
    }

    /** Sessão aberta exigida para contas do tipo caixa. */
    private function sessionFor(FinancialAccount $account): ?string
    {
        if ($account->type !== 'cash') {
            return null;
        }
        $session = CashSession::query()->where('account_id', $account->id)->where('status', 'open')->value('id');
        if ($session === null) {
            throw ValidationException::withMessages(['account_id' => "O caixa \"{$account->name}\" está fechado. Abra o caixa antes de movimentar."]);
        }

        return $session;
    }
}
