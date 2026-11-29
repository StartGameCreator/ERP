<?php

namespace App\Modules\Agenda\Http\Controllers;

use App\Modules\Agenda\Models\Appointment;
use App\Modules\Agenda\Models\Block;
use App\Modules\Agenda\Models\Professional;
use App\Modules\Agenda\Services\AgendaCheckout;
use App\Modules\Agenda\Services\AgendaService;
use App\Modules\MasterData\Models\Person;
use App\Modules\MasterData\Models\Product;
use App\Modules\MasterData\Services\PriceResolver;
use App\Modules\Pos\Http\Controllers\PosController;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** Agenda do dia, horários livres, agendar/remarcar, situação do atendimento e fechamento no caixa. */
class AgendaController
{
    public function __construct(private AgendaService $agenda, private TenantContext $context) {}

    /** Dia da filial: profissionais ativos com expediente, agendamentos e bloqueios; mais o necessário para cobrar. */
    public function day(Request $request): JsonResponse
    {
        $data = $request->validate(['branch_id' => ['required', 'uuid'], 'date' => ['required', 'date_format:Y-m-d']]);
        $tenant = $this->context->tenant();
        $timezone = $tenant->timezone ?: 'America/Sao_Paulo';
        $from = Carbon::parse($data['date'], $timezone)->startOfDay()->utc();
        $to = $from->copy()->addDay();
        $professionals = Professional::query()->with('services')->where('branch_id', $data['branch_id'])->where('active', true)->orderBy('position')->orderBy('name')->get();
        $appointments = Appointment::query()->with('product')->whereIn('professional_id', $professionals->pluck('id'))
            ->where('starts_at', '<', $to)->where('ends_at', '>', $from)->orderBy('starts_at')->get()->groupBy('professional_id');
        $blocks = Block::query()->whereIn('professional_id', $professionals->pluck('id'))->where('starts_at', '<', $to)->where('ends_at', '>', $from)->get()->groupBy('professional_id');

        return ApiResponse::success([
            'date' => $data['date'], 'timezone' => $timezone, 'slot_minutes' => (int) ($tenant->agenda_slot_minutes ?: 15),
            'professionals' => $professionals->map(fn (Professional $p) => $p->only(['id', 'name', 'color']) + [
                'service_ids' => $p->services->pluck('product_id')->all(),
                'hours' => array_map(fn ($w) => ['starts_at' => $w[0]->toIso8601String(), 'ends_at' => $w[1]->toIso8601String()], $this->agenda->windows($p, $data['date'], $timezone)),
                'appointments' => ($appointments[$p->id] ?? collect())->map(fn (Appointment $a) => self::present($a))->values()->all(),
                'blocks' => ($blocks[$p->id] ?? collect())->map(fn (Block $b) => $b->only(['id', 'reason']) + ['starts_at' => $b->starts_at->toIso8601String(), 'ends_at' => $b->ends_at->toIso8601String()])->values()->all(),
            ])->all(),
            'checkout' => array_intersect_key(app(PosController::class)->bootstrap()->getData(true)['data'],
                array_flip(['payment_methods', 'cash_sessions', 'requires_cash_session', 'fiscal', 'online_payments'])),
        ]);
    }

    /** Serviços ativos com duração e preço padrão. */
    public function services(PriceResolver $prices): JsonResponse
    {
        return ApiResponse::success(Product::query()->where('active', true)->where('type', 'service')->orderBy('name')->get()
            ->map(fn (Product $p) => ['id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'duration_minutes' => $p->duration_minutes ?: AgendaService::DEFAULT_DURATION,
                'price_cents' => $prices->priceFor($p)['price_cents']])->all());
    }

    /** Clientes para agendar (nome, telefone ou documento). */
    public function customers(Request $request): JsonResponse
    {
        $q = trim((string) ($request->validate(['q' => ['required', 'string', 'min:2', 'max:60']])['q']));
        $like = '%'.addcslashes($q, '%_\\').'%';
        $digits = preg_replace('/\D/', '', $q);

        return ApiResponse::success(Person::query()->where('active', true)
            ->where(fn ($w) => $w->where('name', 'ilike', $like)->when(strlen($digits) >= 4, fn ($x) => $x->orWhere('phone', 'like', "%{$digits}%")->orWhere('document', 'like', "{$digits}%")))
            ->orderBy('name')->limit(10)->get(['id', 'name', 'phone', 'document', 'email'])->all());
    }

    public function availability(Request $request): JsonResponse
    {
        $data = $request->validate(['professional_id' => ['required', 'uuid'], 'product_id' => ['required', 'uuid'], 'date' => ['required', 'date_format:Y-m-d']]);
        $professional = Professional::query()->where('active', true)->findOrFail($data['professional_id']);
        $service = Product::query()->where('type', 'service')->findOrFail($data['product_id']);

        return ApiResponse::success(['slots' => $this->agenda->availability($this->context->tenant(), $professional, $service, $data['date'])]
            + $this->agenda->terms($professional, $service));
    }

    public function store(Request $request): JsonResponse
    {
        $appointment = $this->agenda->save($this->context->tenant(), $this->validated($request));

        return ApiResponse::success(self::present($appointment->load('product')), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $appointment = $this->agenda->save($this->context->tenant(), $this->validated($request), Appointment::query()->findOrFail($id));

        return ApiResponse::success(self::present($appointment->load('product')));
    }

    public function status(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['confirmed', 'arrived', 'in_service', 'ready', 'canceled', 'no_show'])], 'reason' => ['nullable', 'string', 'max:255']]);
        $appointment = $this->agenda->transition(Appointment::query()->findOrFail($id), $data['status'], $data['reason'] ?? null);

        return ApiResponse::success(self::present($appointment->load('product')));
    }

    public function checkout(Request $request, AgendaCheckout $checkout): JsonResponse
    {
        $data = $request->validate([
            'appointment_ids' => ['required', 'array', 'min:1', 'max:10'], 'appointment_ids.*' => ['uuid', 'distinct'],
            'cash_session_id' => ['nullable', 'uuid'], 'document' => ['nullable', Rule::in(['nfse', 'none'])], 'discount_cents' => ['nullable', 'integer', 'min:0'],
            'customer_document' => ['nullable', 'string', 'max:20'], 'customer_name' => ['nullable', 'string', 'max:200'],
            'payments' => ['required', 'array', 'min:1', 'max:10'], 'payments.*.payment_method_id' => ['required', 'uuid'],
            'payments.*.amount_cents' => ['required', 'integer', 'min:1'], 'payments.*.charge_id' => ['nullable', 'uuid', 'distinct'],
        ], ['payments.required' => 'Informe o pagamento.']);
        $result = $checkout->close($this->context->tenant(), $data['appointment_ids'], $data);

        return ApiResponse::success(['order_id' => $result['order']->id, 'order_number' => $result['order']->number, 'change_cents' => $result['change_cents'],
            'documents' => array_map(fn ($d) => $d->only(['id', 'model', 'number', 'status']), $result['documents']), 'document_error' => $result['document_error']], 201);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'professional_id' => ['required', 'uuid'], 'product_id' => ['required', 'uuid'], 'starts_at' => ['required', 'date'],
            'customer_id' => ['nullable', 'uuid'], 'customer_name' => ['nullable', 'string', 'max:120'], 'customer_phone' => ['nullable', 'string', 'max:20'],
            'customer_email' => ['nullable', 'email', 'max:160'], 'notes' => ['nullable', 'string', 'max:255'], 'price_cents' => ['nullable', 'integer', 'min:0'], 'outside_hours' => ['boolean'],
            'card_id' => ['nullable', 'uuid'], 'authorization' => ['nullable', 'string', 'max:30'], 'pet_id' => ['nullable', 'uuid'],
        ]);
    }

    /** @return array<string, mixed> */
    public static function present(Appointment $a): array
    {
        return $a->only(['id', 'branch_id', 'professional_id', 'product_id', 'customer_id', 'customer_name', 'customer_phone', 'customer_email', 'price_cents', 'status', 'source', 'notes', 'cancel_reason', 'sales_order_id', 'card_id', 'authorization', 'insurer_price_cents', 'pet_id'])
            + ['pet' => $a->pet_id ? $a->pet?->name : null, 'ready_at' => $a->ready_at?->toIso8601String(), 'service' => $a->product?->name, 'starts_at' => $a->starts_at->toIso8601String(), 'ends_at' => $a->ends_at->toIso8601String()];
    }
}
