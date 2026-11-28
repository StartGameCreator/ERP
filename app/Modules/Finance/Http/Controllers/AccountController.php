<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Modules\Finance\Models\CashSession;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\FinancialEntry;
use App\Modules\Finance\Services\CashBook;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Support\TenantContext;
use App\Modules\Trade\Support\TradeRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Contas financeiras, saldos, extrato da conta, lançamentos avulsos e transferências. */
class AccountController
{
    public function __construct(private CashBook $book, private TenantContext $context) {}

    public function index(): JsonResponse
    {
        $open = CashSession::query()->where('status', 'open')->pluck('id', 'account_id');
        $accounts = FinancialAccount::query()->orderByDesc('active')->orderBy('name')->get();

        return ApiResponse::success($accounts->map(fn (FinancialAccount $a) => self::present($a) + ['balance_cents' => $a->balance(), 'open_session_id' => $open[$a->id] ?? null])->all());
    }

    public function store(Request $request): JsonResponse
    {
        $account = FinancialAccount::create($request->validate($this->rules(null)) + ['opening_date' => now()->toDateString()]);

        return ApiResponse::success(self::present($account) + ['balance_cents' => $account->balance(), 'open_session_id' => null], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $account = FinancialAccount::findOrFail($id);
        $data = $request->validate($this->rules($account));
        // Saldo inicial e tipo só mudam enquanto a conta não tem lançamentos.
        if ($account->entries()->exists()) {
            unset($data['opening_balance_cents'], $data['type']);
        }
        $account->update($data);

        return ApiResponse::success(self::present($account) + ['balance_cents' => $account->balance()]);
    }

    /** Extrato da conta: lançamentos do período, com saldo anterior. */
    public function statement(Request $request, string $id): JsonResponse
    {
        $account = FinancialAccount::findOrFail($id);
        $data = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:200']]);
        $from = $data['from'] ?? now()->startOfMonth()->toDateString();
        $to = $data['to'] ?? now()->toDateString();

        $page = FinancialEntry::query()->with('category:id,name')->where('account_id', $account->id)
            ->whereBetween('entry_date', [$from, $to])->orderBy('entry_date')->orderBy('seq')
            ->paginate($data['per_page'] ?? 100);

        return ApiResponse::success($page->getCollection()->map(self::presentEntry(...))->all(), 200, [
            'pagination' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
            'previous_balance_cents' => $account->balance(now()->parse($from)->subDay()->toDateString()),
            'balance_cents' => $account->balance(),
        ]);
    }

    /** Lançamento avulso (despesa ou receita sem título), com categoria obrigatória. */
    public function entry(Request $request, string $id): JsonResponse
    {
        $account = FinancialAccount::findOrFail($id);
        $data = $request->validate([
            'direction' => ['required', Rule::in(['in', 'out'])],
            'amount_cents' => ['required', 'integer', 'min:1'],
            'entry_date' => ['required', 'date'],
            'category_id' => ['required', 'uuid', TradeRules::own('financial_categories')],
            'description' => ['required', 'string', 'max:200'],
        ]);
        $entry = DB::transaction(fn () => $this->book->post($account, $data['direction'], $data['amount_cents'], $data['entry_date'], 'manual', $data['description'], ['category_id' => $data['category_id']]));

        return ApiResponse::success(self::presentEntry($entry), 201);
    }

    public function transfer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from_account_id' => ['required', 'uuid', TradeRules::own('financial_accounts')],
            'to_account_id' => ['required', 'uuid', 'different:from_account_id', TradeRules::own('financial_accounts')],
            'amount_cents' => ['required', 'integer', 'min:1'],
            'entry_date' => ['required', 'date'],
            'description' => ['nullable', 'string', 'max:200'],
        ]);
        $from = FinancialAccount::findOrFail($data['from_account_id']);
        $to = FinancialAccount::findOrFail($data['to_account_id']);
        $transfer = (string) Str::uuid();
        $text = $data['description'] ?? "Transferência {$from->name} → {$to->name}";

        DB::transaction(function () use ($from, $to, $data, $transfer, $text) {
            $this->book->post($from, 'out', $data['amount_cents'], $data['entry_date'], 'transfer', $text, ['transfer_id' => $transfer]);
            $this->book->post($to, 'in', $data['amount_cents'], $data['entry_date'], 'transfer', $text, ['transfer_id' => $transfer]);
        });

        return ApiResponse::success(['transfer_id' => $transfer], 201);
    }

    /** @return array<string, array<int, mixed>> */
    private function rules(?FinancialAccount $account): array
    {
        return [
            'type' => [$account ? 'sometimes' : 'required', Rule::in(['bank', 'cash', 'wallet'])],
            'name' => ['required', 'string', 'max:80', Rule::unique('financial_accounts', 'name')->where('tenant_id', $this->context->tenantId())->ignore($account?->id)],
            'branch_id' => ['nullable', 'uuid', TradeRules::own('branches')],
            'bank_code' => ['nullable', 'string', 'max:5'],
            'agency' => ['nullable', 'string', 'max:10'],
            'number' => ['nullable', 'string', 'max:20'],
            'opening_balance_cents' => ['nullable', 'integer'],
            'active' => ['boolean'],
        ];
    }

    /** @return array<string,mixed> */
    public static function present(FinancialAccount $a): array
    {
        return $a->only(['id', 'type', 'name', 'branch_id', 'bank_code', 'agency', 'number', 'opening_balance_cents', 'active']) + ['opening_date' => $a->opening_date?->toDateString()];
    }

    /** @return array<string,mixed> */
    public static function presentEntry(FinancialEntry $e): array
    {
        return [
            'id' => $e->id, 'account_id' => $e->account_id, 'direction' => $e->direction, 'amount_cents' => $e->amount_cents,
            'signed_cents' => $e->signedCents(), 'entry_date' => $e->entry_date->toDateString(), 'origin' => $e->origin,
            'description' => $e->description, 'category' => $e->category?->name, 'title_id' => $e->title_id,
            'reconciled' => $e->reconciled_at !== null, 'reverses_entry_id' => $e->reverses_entry_id,
        ];
    }
}
