<?php

namespace App\Modules\Finance\Services;

use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\FinancialEntry;
use App\Modules\Finance\Models\StatementImport;
use App\Modules\Finance\Models\StatementLine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Conciliação bancária: cada linha do extrato é casada com um lançamento da mesma conta
 * (mesmo valor e sentido, data até 3 dias de diferença). Pareamento automático só quando há
 * exatamente um candidato; o resto fica para o usuário parear, ignorar ou lançar.
 */
class ReconciliationService
{
    public const DATE_TOLERANCE_DAYS = 3;

    public function __construct(private OfxParser $parser, private CashBook $book) {}

    /** @return array{import: StatementImport, imported: int, duplicates: int, matched: int} */
    public function import(FinancialAccount $account, string $fileName, string $content): array
    {
        if ($account->type === 'cash') {
            throw ValidationException::withMessages(['account_id' => 'Extrato bancário é para contas de banco ou carteira digital.']);
        }
        $parsed = $this->parser->parse($content);

        return DB::transaction(function () use ($account, $fileName, $parsed) {
            $import = StatementImport::create([
                'tenant_id' => $account->tenant_id, 'account_id' => $account->id, 'file_name' => mb_substr($fileName, 0, 200),
                'period_start' => $parsed['start'], 'period_end' => $parsed['end'], 'user_id' => Auth::id(),
            ]);
            $imported = $duplicates = $matched = 0;
            foreach ($parsed['transactions'] as $t) {
                if (StatementLine::query()->where('account_id', $account->id)->where('fitid', $t['fitid'])->exists()) {
                    $duplicates++;

                    continue;
                }
                $line = StatementLine::create($t + ['tenant_id' => $account->tenant_id, 'statement_import_id' => $import->id, 'account_id' => $account->id]);
                $imported++;
                $candidates = $this->candidates($line)->limit(2)->get();
                if ($candidates->count() === 1) {
                    $this->match($line, $candidates->first());
                    $matched++;
                }
            }
            $import->forceFill(['lines_count' => $imported])->save();

            return ['import' => $import, 'imported' => $imported, 'duplicates' => $duplicates, 'matched' => $matched];
        });
    }

    /** Lançamentos ainda não conciliados que podem corresponder à linha. */
    public function candidates(StatementLine $line): Builder
    {
        $date = Carbon::parse($line->posted_at);

        return FinancialEntry::query()
            ->where('account_id', $line->account_id)
            ->whereNull('reconciled_at')
            ->where('direction', $line->amount_cents >= 0 ? 'in' : 'out')
            ->where('amount_cents', abs($line->amount_cents))
            ->whereBetween('entry_date', [$date->copy()->subDays(self::DATE_TOLERANCE_DAYS)->toDateString(), $date->copy()->addDays(self::DATE_TOLERANCE_DAYS)->toDateString()])
            ->orderByRaw('abs(entry_date - ?::date)', [$date->toDateString()]);
    }

    public function match(StatementLine $line, FinancialEntry $entry): StatementLine
    {
        if ($line->status === 'matched') {
            throw ValidationException::withMessages(['line' => 'Esta linha já está conciliada.']);
        }
        if ($entry->account_id !== $line->account_id || $entry->reconciled_at !== null
            || $entry->amount_cents !== abs($line->amount_cents) || $entry->direction !== ($line->amount_cents >= 0 ? 'in' : 'out')) {
            throw ValidationException::withMessages(['entry_id' => 'O lançamento precisa ser da mesma conta, com o mesmo valor e sentido, e ainda não conciliado.']);
        }
        DB::transaction(function () use ($line, $entry) {
            $entry->forceFill(['reconciled_at' => now()])->save();
            $line->forceFill(['status' => 'matched', 'entry_id' => $entry->id])->save();
        });

        return $line;
    }

    public function unmatch(StatementLine $line): StatementLine
    {
        DB::transaction(function () use ($line) {
            $line->entry?->forceFill(['reconciled_at' => null])->save();
            $line->forceFill(['status' => 'unmatched', 'entry_id' => null])->save();
        });

        return $line;
    }

    public function ignore(StatementLine $line): StatementLine
    {
        if ($line->status === 'matched') {
            throw ValidationException::withMessages(['line' => 'Desfaça o pareamento antes de ignorar.']);
        }
        $line->forceFill(['status' => 'ignored'])->save();

        return $line;
    }

    /** Lança no sistema o que só está no extrato (tarifa, rendimento…) e já concilia. */
    public function createEntry(StatementLine $line, ?string $categoryId, string $description): StatementLine
    {
        if ($line->status === 'matched') {
            throw ValidationException::withMessages(['line' => 'Esta linha já está conciliada.']);
        }

        return DB::transaction(function () use ($line, $categoryId, $description) {
            $account = FinancialAccount::query()->findOrFail($line->account_id);
            $entry = $this->book->post($account, $line->amount_cents >= 0 ? 'in' : 'out', abs($line->amount_cents), Carbon::parse($line->posted_at)->toDateString(), 'statement', $description, ['category_id' => $categoryId]);
            $line->forceFill(['status' => 'unmatched'])->save();

            return $this->match($line, $entry);
        });
    }
}
