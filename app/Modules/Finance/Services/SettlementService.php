<?php

namespace App\Modules\Finance\Services;

use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\Settlement;
use App\Modules\Finance\Models\Title;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Baixa de títulos (total ou parcial) com juros, multa e desconto; estorno de baixa.
 * Cada baixa gera um lançamento na conta (entrada para receber, saída para pagar).
 */
class SettlementService
{
    public function __construct(private CashBook $book) {}

    /**
     * Encargos sugeridos por atraso (só títulos a receber): multa fixa + juros mensais pró-rata dia,
     * sobre o valor em aberto, conforme a configuração da empresa.
     *
     * @return array{days_late: int, interest_cents: int, fine_cents: int, open_cents: int}
     */
    public function suggestCharges(Title $title, Carbon $paidAt): array
    {
        $open = $title->openCents();
        $days = max(0, (int) $title->due_date->startOfDay()->diffInDays($paidAt->copy()->startOfDay(), false));
        if ($title->kind !== 'receivable' || $days === 0 || $open === 0) {
            return ['days_late' => $days, 'interest_cents' => 0, 'fine_cents' => 0, 'open_cents' => $open];
        }
        $tenant = Tenant::withoutGlobalScopes()->findOrFail($title->tenant_id);

        return [
            'days_late' => $days,
            'fine_cents' => (int) round($open * $tenant->fin_fine_bp / 10000),
            'interest_cents' => (int) round($open * $tenant->fin_interest_monthly_bp / 10000 / 30 * $days),
            'open_cents' => $open,
        ];
    }

    /**
     * @param  array{account_id: string, paid_at: string, principal_cents: int, interest_cents?: ?int, fine_cents?: ?int, discount_cents?: ?int, payment_method_id?: ?string}  $data
     */
    public function settle(Title $title, array $data): Settlement
    {
        return DB::transaction(function () use ($title, $data) {
            $title = Title::query()->lockForUpdate()->findOrFail($title->id);
            if (! in_array($title->status, ['open', 'partial'], true)) {
                throw ValidationException::withMessages(['status' => 'Este título não está em aberto.']);
            }
            $principal = (int) $data['principal_cents'];
            if ($principal <= 0 || $principal > $title->openCents()) {
                throw ValidationException::withMessages(['principal_cents' => 'O valor baixado deve ser maior que zero e no máximo o valor em aberto ('.$this->money($title->openCents()).').']);
            }
            $paidAt = Carbon::parse($data['paid_at']);
            $suggested = $this->suggestCharges($title, $paidAt);
            $interest = (int) ($data['interest_cents'] ?? $suggested['interest_cents']);
            $fine = (int) ($data['fine_cents'] ?? $suggested['fine_cents']);
            $discount = (int) ($data['discount_cents'] ?? 0);
            $total = $principal + $interest + $fine - $discount;
            if ($total <= 0) {
                throw ValidationException::withMessages(['discount_cents' => 'O desconto não pode zerar a baixa.']);
            }

            $account = FinancialAccount::query()->findOrFail($data['account_id']);
            $entry = $this->book->post($account, $title->kind === 'receivable' ? 'in' : 'out', $total, $paidAt->toDateString(), 'settlement',
                ($title->kind === 'receivable' ? 'Recebimento' : 'Pagamento')." — título {$title->number}: {$title->description}",
                ['title_id' => $title->id, 'category_id' => $title->category_id]);

            $title->paid_cents += $principal;
            $title->interest_cents += $interest;
            $title->fine_cents += $fine;
            $title->discount_cents += $discount;
            $title->refreshStatus();
            $title->save();

            return Settlement::create([
                'tenant_id' => $title->tenant_id, 'title_id' => $title->id, 'entry_id' => $entry->id, 'payment_method_id' => $data['payment_method_id'] ?? null,
                'paid_at' => $paidAt->toDateString(), 'principal_cents' => $principal, 'interest_cents' => $interest, 'fine_cents' => $fine,
                'discount_cents' => $discount, 'total_cents' => $total, 'user_id' => Auth::id(),
            ]);
        });
    }

    /** Estorna a baixa: lançamento inverso na mesma conta e o título volta a ficar em aberto. */
    public function reverse(Settlement $settlement): Settlement
    {
        return DB::transaction(function () use ($settlement) {
            $settlement = Settlement::query()->lockForUpdate()->findOrFail($settlement->id);
            if ($settlement->reversed_at !== null) {
                throw ValidationException::withMessages(['settlement' => 'Esta baixa já foi estornada.']);
            }
            $title = Title::query()->lockForUpdate()->findOrFail($settlement->title_id);

            $this->book->reverse($settlement->entry, now()->toDateString(), "Estorno da baixa do título {$title->number}");

            $title->paid_cents -= $settlement->principal_cents;
            $title->interest_cents -= $settlement->interest_cents;
            $title->fine_cents -= $settlement->fine_cents;
            $title->discount_cents -= $settlement->discount_cents;
            $title->refreshStatus();
            $title->save();
            $settlement->forceFill(['reversed_at' => now()])->save();

            return $settlement;
        });
    }

    private function money(int $cents): string
    {
        return 'R$ '.number_format($cents / 100, 2, ',', '.');
    }
}
