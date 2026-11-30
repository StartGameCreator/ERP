<?php

namespace App\Modules\Finance\Services;

use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\FinancialEntry;
use App\Modules\Finance\Models\Title;
use Illuminate\Support\Carbon;

/**
 * Fluxo de caixa por período: realizado (lançamentos) + previsto (títulos em aberto pelo vencimento),
 * com saldo projetado. Títulos vencidos antes do início aparecem à parte ("vencidos").
 * Transferências entre contas incluídas se anulam no total.
 */
class CashFlowService
{
    /**
     * @param  array<int,string>  $accountIds  vazio = todas as contas ativas
     * @return array<string,mixed>
     */
    public function report(Carbon $from, Carbon $to, string $group, array $accountIds = []): array
    {
        $accounts = FinancialAccount::query()->where('active', true)->when($accountIds, fn ($q) => $q->whereIn('id', $accountIds))->get();
        $ids = $accounts->pluck('id')->all();
        $opening = $accounts->sum(fn (FinancialAccount $a) => $a->balance($from->copy()->subDay()->toDateString()));

        $periods = [];
        foreach ($this->buckets($from, $to, $group) as [$key, $start, $end]) {
            $periods[$key] = ['period' => $key, 'start' => $start->toDateString(), 'end' => $end->toDateString(), 'realized_in' => 0, 'realized_out' => 0, 'forecast_in' => 0, 'forecast_out' => 0];
        }

        FinancialEntry::query()->whereIn('account_id', $ids)->whereBetween('entry_date', [$from->toDateString(), $to->toDateString()])
            ->get(['direction', 'amount_cents', 'entry_date'])
            ->each(function (FinancialEntry $e) use (&$periods, $group) {
                $periods[$this->keyFor($e->entry_date, $group)][$e->direction === 'in' ? 'realized_in' : 'realized_out'] += $e->amount_cents;
            });

        $openTitles = Title::query()->whereIn('status', ['open', 'partial'])->where('due_date', '<=', $to->toDateString())->get();
        $overdue = ['receivable' => 0, 'payable' => 0];
        foreach ($openTitles as $title) {
            if ($title->due_date->lt($from)) {
                $overdue[$title->kind] += $title->openCents();

                continue;
            }
            $periods[$this->keyFor($title->due_date, $group)][$title->kind === 'receivable' ? 'forecast_in' : 'forecast_out'] += $title->openCents();
        }

        $balance = $opening;
        foreach ($periods as &$p) {
            $p['net'] = $p['realized_in'] - $p['realized_out'] + $p['forecast_in'] - $p['forecast_out'];
            $balance += $p['net'];
            $p['projected_balance'] = $balance;
        }
        unset($p);

        return [
            'from' => $from->toDateString(), 'to' => $to->toDateString(), 'group' => $group,
            'opening_balance' => $opening, 'overdue_receivable' => $overdue['receivable'], 'overdue_payable' => $overdue['payable'],
            'periods' => array_values($periods), 'closing_projected' => $balance,
        ];
    }

    /** @return array<int, array{0: string, 1: Carbon, 2: Carbon}> */
    private function buckets(Carbon $from, Carbon $to, string $group): array
    {
        $buckets = [];
        $cursor = $from->copy();
        while ($cursor->lte($to)) {
            $end = match ($group) {
                'day' => $cursor->copy(),
                'week' => $cursor->copy()->endOfWeek(),
                default => $cursor->copy()->endOfMonth(),
            };
            $buckets[] = [$this->keyFor($cursor, $group), $cursor->copy(), $end->min($to)];
            $cursor = $end->copy()->addDay()->startOfDay();
        }

        return $buckets;
    }

    private function keyFor(Carbon $date, string $group): string
    {
        return match ($group) {
            'day' => $date->toDateString(),
            'week' => $date->copy()->startOfWeek()->toDateString(),
            default => $date->format('Y-m'),
        };
    }
}
