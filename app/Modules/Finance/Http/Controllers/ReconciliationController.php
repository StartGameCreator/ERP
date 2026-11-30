<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\FinancialEntry;
use App\Modules\Finance\Models\StatementImport;
use App\Modules\Finance\Models\StatementLine;
use App\Modules\Finance\Services\ReconciliationService;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Trade\Support\TradeRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Conciliação bancária por extrato OFX. */
class ReconciliationController
{
    public function __construct(private ReconciliationService $reconciliation) {}

    public function imports(Request $request): JsonResponse
    {
        $accountId = $request->validate(['account_id' => ['nullable', 'uuid']])['account_id'] ?? null;
        $imports = StatementImport::query()->when($accountId, fn ($q, $v) => $q->where('account_id', $v))->latest()->limit(50)->get();

        return ApiResponse::success($imports->map(fn (StatementImport $i) => [
            'id' => $i->id, 'account_id' => $i->account_id, 'file_name' => $i->file_name, 'lines_count' => $i->lines_count,
            'period_start' => $i->period_start?->toDateString(), 'period_end' => $i->period_end?->toDateString(), 'created_at' => $i->created_at?->toIso8601String(),
        ])->all());
    }

    public function import(Request $request): JsonResponse
    {
        $data = $request->validate([
            'account_id' => ['required', 'uuid', TradeRules::own('financial_accounts')],
            'file' => ['required', 'file', 'max:5120'],
        ]);
        $result = $this->reconciliation->import(FinancialAccount::findOrFail($data['account_id']), $request->file('file')->getClientOriginalName(), (string) file_get_contents($request->file('file')->getRealPath()));

        return ApiResponse::success(['import_id' => $result['import']->id, 'imported' => $result['imported'], 'duplicates' => $result['duplicates'], 'matched' => $result['matched']], 201);
    }

    public function lines(Request $request): JsonResponse
    {
        $data = $request->validate([
            'account_id' => ['required', 'uuid'],
            'status' => ['nullable', Rule::in(['unmatched', 'matched', 'ignored'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $page = StatementLine::query()->with('entry')->where('account_id', $data['account_id'])
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->orderBy('posted_at')->paginate($data['per_page'] ?? 100);

        return ApiResponse::paginated($page, $page->getCollection()->map(self::present(...))->all());
    }

    public function candidates(string $id): JsonResponse
    {
        $line = StatementLine::findOrFail($id);

        return ApiResponse::success($this->reconciliation->candidates($line)->limit(20)->get()->map(AccountController::presentEntry(...))->all());
    }

    public function match(Request $request, string $id): JsonResponse
    {
        $entryId = $request->validate(['entry_id' => ['required', 'uuid']])['entry_id'];

        return ApiResponse::success(self::present($this->reconciliation->match(StatementLine::findOrFail($id), FinancialEntry::findOrFail($entryId))));
    }

    public function unmatch(string $id): JsonResponse
    {
        return ApiResponse::success(self::present($this->reconciliation->unmatch(StatementLine::findOrFail($id))));
    }

    public function ignore(string $id): JsonResponse
    {
        return ApiResponse::success(self::present($this->reconciliation->ignore(StatementLine::findOrFail($id))));
    }

    public function createEntry(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['category_id' => ['required', 'uuid', TradeRules::own('financial_categories')], 'description' => ['required', 'string', 'max:200']]);

        return ApiResponse::success(self::present($this->reconciliation->createEntry(StatementLine::findOrFail($id), $data['category_id'], $data['description'])->load('entry')), 201);
    }

    /** @return array<string,mixed> */
    public static function present(StatementLine $l): array
    {
        return [
            'id' => $l->id, 'posted_at' => $l->posted_at->toDateString(), 'amount_cents' => $l->amount_cents, 'memo' => $l->memo, 'status' => $l->status,
            'entry' => $l->entry ? AccountController::presentEntry($l->entry) : null,
        ];
    }
}
