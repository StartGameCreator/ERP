<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Modules\Finance\Models\Settlement;
use App\Modules\Finance\Models\Title;
use App\Modules\Finance\Services\SettlementService;
use App\Modules\Finance\Services\TitleService;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Support\TenantContext;
use App\Modules\Trade\Support\TradeRules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Contas a receber e a pagar: lista, título avulso, baixa (com encargos) e estorno. */
class TitleController
{
    public function __construct(private TitleService $titles, private SettlementService $settlements, private TenantContext $context) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(['receivable', 'payable'])],
            'status' => ['nullable', Rule::in(['open', 'partial', 'paid', 'canceled', 'overdue', 'pending'])],
            'q' => ['nullable', 'string', 'max:100'],
            'person_id' => ['nullable', 'uuid'],
            'due_from' => ['nullable', 'date'],
            'due_to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Title::query()->with(['person:id,name,trade_name', 'category:id,name'])->where('kind', $data['kind'])
            ->when($data['status'] ?? null, fn (Builder $q, string $s) => match ($s) {
                'overdue' => $q->whereIn('status', ['open', 'partial'])->where('due_date', '<', now()->toDateString()),
                'pending' => $q->whereIn('status', ['open', 'partial']),
                default => $q->where('status', $s),
            })
            ->when($data['person_id'] ?? null, fn (Builder $q, string $v) => $q->where('person_id', $v))
            ->when($data['due_from'] ?? null, fn (Builder $q, string $v) => $q->where('due_date', '>=', $v))
            ->when($data['due_to'] ?? null, fn (Builder $q, string $v) => $q->where('due_date', '<=', $v))
            ->when($data['q'] ?? null, function (Builder $query, string $term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $query->where(fn (Builder $q) => $q->where('description', 'ilike', $like)->orWhereHas('person', fn (Builder $p) => $p->where('name', 'ilike', $like))
                    ->when(ctype_digit($term), fn (Builder $n) => $n->orWhere('number', (int) $term)));
            });

        $totals = (clone $query)->toBase()->selectRaw('coalesce(sum(amount_cents - paid_cents - deducted_cents) filter (where status in (?, ?)), 0) as open_cents', ['open', 'partial'])->value('open_cents');
        $page = $query->orderBy('due_date')->orderBy('number')->paginate($data['per_page'] ?? 25);

        return ApiResponse::success($page->getCollection()->map(self::present(...))->all(), 200, [
            'pagination' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
            'open_total_cents' => (int) $totals,
        ]);
    }

    public function show(string $id): JsonResponse
    {
        $title = Title::query()->with(['person', 'category', 'settlements' => fn ($q) => $q->orderBy('created_at')])->findOrFail($id);

        return ApiResponse::success(self::present($title) + [
            'notes' => $title->notes,
            'settlements' => $title->settlements->map(fn (Settlement $s) => [
                'id' => $s->id, 'paid_at' => $s->paid_at->toDateString(), 'principal_cents' => $s->principal_cents, 'interest_cents' => $s->interest_cents,
                'fine_cents' => $s->fine_cents, 'discount_cents' => $s->discount_cents, 'total_cents' => $s->total_cents,
                'account' => $s->entry?->account?->name, 'reversed' => $s->reversed_at !== null,
            ])->all(),
        ]);
    }

    /** Título avulso (ex.: aluguel, conta de luz, recebimento de serviço). */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules() + ['kind' => ['required', Rule::in(['receivable', 'payable'])], 'amount_cents' => ['required', 'integer', 'min:1']]);
        $title = $this->titles->create($data + ['tenant_id' => $this->context->tenantId()]);

        return ApiResponse::success(self::present($title->load(['person', 'category'])), 201);
    }

    /** Altera vencimento/descrição/categoria; valor só em título sem baixa nem abatimento. */
    public function update(Request $request, string $id): JsonResponse
    {
        $title = Title::findOrFail($id);
        if (! in_array($title->status, ['open', 'partial'], true)) {
            throw ValidationException::withMessages(['status' => 'Só títulos em aberto podem ser alterados.']);
        }
        $data = $request->validate($this->rules() + ['amount_cents' => ['sometimes', 'integer', 'min:1']]);
        if (array_key_exists('amount_cents', $data) && $data['amount_cents'] !== $title->amount_cents && ($title->paid_cents > 0 || $title->deducted_cents > 0)) {
            throw ValidationException::withMessages(['amount_cents' => 'Título com baixa ou abatimento não pode ter o valor alterado.']);
        }
        $title->fill($data);
        $title->refreshStatus();
        $title->save();

        return ApiResponse::success(self::present($title->load(['person', 'category'])));
    }

    public function cancel(string $id): JsonResponse
    {
        return ApiResponse::success(self::present($this->titles->cancel(Title::findOrFail($id))->load(['person', 'category'])));
    }

    /** Juros e multa sugeridos para pagar na data informada. */
    public function charges(Request $request, string $id): JsonResponse
    {
        $date = $request->validate(['paid_at' => ['nullable', 'date']])['paid_at'] ?? now()->toDateString();

        return ApiResponse::success($this->settlements->suggestCharges(Title::findOrFail($id), Carbon::parse($date)));
    }

    public function settle(Request $request, string $id): JsonResponse
    {
        $title = Title::findOrFail($id);
        $data = $request->validate([
            'account_id' => ['required', 'uuid', TradeRules::own('financial_accounts')],
            'paid_at' => ['required', 'date', 'before_or_equal:today'],
            'principal_cents' => ['required', 'integer', 'min:1'],
            'interest_cents' => ['nullable', 'integer', 'min:0'],
            'fine_cents' => ['nullable', 'integer', 'min:0'],
            'discount_cents' => ['nullable', 'integer', 'min:0'],
            'payment_method_id' => ['nullable', 'uuid', TradeRules::own('payment_methods')],
        ]);
        $settlement = $this->settlements->settle($title, $data);

        return ApiResponse::success(['settlement_id' => $settlement->id, 'total_cents' => $settlement->total_cents] + self::present($title->fresh(['person', 'category'])), 201);
    }

    public function reverse(string $settlementId): JsonResponse
    {
        $settlement = $this->settlements->reverse(Settlement::findOrFail($settlementId));

        return ApiResponse::success(self::present(Title::with(['person', 'category'])->findOrFail($settlement->title_id)));
    }

    /** @return array<string, array<int, mixed>> */
    private function rules(): array
    {
        return [
            'person_id' => ['nullable', 'uuid', TradeRules::own('people')],
            'category_id' => ['nullable', 'uuid', TradeRules::own('financial_categories')],
            'branch_id' => ['nullable', 'uuid', TradeRules::own('branches')],
            'description' => ['required', 'string', 'max:200'],
            'due_date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @return array<string,mixed> */
    public static function present(Title $t): array
    {
        return [
            'id' => $t->id, 'kind' => $t->kind, 'number' => $t->number, 'status' => $t->status, 'overdue' => $t->isOverdue(),
            'person' => $t->person ? ['id' => $t->person->id, 'name' => $t->person->trade_name ?: $t->person->name] : null,
            'category' => $t->category ? ['id' => $t->category->id, 'name' => $t->category->name] : null,
            'description' => $t->description, 'installment' => $t->installment, 'installments' => $t->installments,
            'document_type' => $t->document_type, 'document_id' => $t->document_id,
            'issue_date' => $t->issue_date->toDateString(), 'due_date' => $t->due_date->toDateString(),
            'amount_cents' => $t->amount_cents, 'paid_cents' => $t->paid_cents, 'deducted_cents' => $t->deducted_cents, 'open_cents' => $t->openCents(),
            'interest_cents' => $t->interest_cents, 'fine_cents' => $t->fine_cents, 'discount_cents' => $t->discount_cents,
        ];
    }
}
