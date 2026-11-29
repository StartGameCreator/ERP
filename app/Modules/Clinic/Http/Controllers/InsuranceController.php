<?php

namespace App\Modules\Clinic\Http\Controllers;

use App\Modules\Agenda\Models\Appointment;
use App\Modules\Clinic\Models\Claim;
use App\Modules\Clinic\Models\ClaimBatch;
use App\Modules\Clinic\Models\InsurancePlan;
use App\Modules\Clinic\Models\Insurer;
use App\Modules\Clinic\Models\InsurerPrice;
use App\Modules\Clinic\Models\Patient;
use App\Modules\Clinic\Models\PatientCard;
use App\Modules\Clinic\Services\InsuranceService;
use App\Modules\MasterData\Models\Person;
use App\Modules\MasterData\Models\Product;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Convênios: operadoras, planos, tabela de preços, carteirinhas, guias, lotes e retorno. */
class InsuranceController
{
    public function __construct(private InsuranceService $insurance, private TenantContext $context) {}

    public function insurers(): JsonResponse
    {
        return ApiResponse::success(Insurer::query()->with(['plans', 'prices'])->orderBy('name')->get()->map(fn (Insurer $i) => self::insurer($i))->all());
    }

    public function storeInsurer(Request $request): JsonResponse
    {
        $data = $this->insurerData($request, true);
        $insurer = DB::transaction(function () use ($data) {
            $personId = $data['person_id'] ?? Person::create(['tenant_id' => $this->context->tenantId(), 'kind' => 'company', 'name' => $data['name'],
                'document' => isset($data['document']) ? preg_replace('/\D/', '', $data['document']) : null, 'roles' => ['customer'], 'ie_indicator' => 9, 'active' => true])->id;

            return Insurer::create(['tenant_id' => $this->context->tenantId(), 'person_id' => $personId, 'name' => $data['name'], 'ans_code' => $data['ans_code'] ?? null,
                'payment_days' => $data['payment_days'] ?? 30]);
        });

        return ApiResponse::success(self::insurer($insurer->load(['plans', 'prices'])), 201);
    }

    public function updateInsurer(Request $request, string $id): JsonResponse
    {
        $insurer = Insurer::query()->findOrFail($id);
        $insurer->fill(array_intersect_key($this->insurerData($request, false), array_flip(['name', 'ans_code', 'payment_days', 'active'])))->save();

        return ApiResponse::success(self::insurer($insurer->load(['plans', 'prices'])));
    }

    public function storePlan(Request $request, string $id): JsonResponse
    {
        $insurer = Insurer::query()->findOrFail($id);
        $name = $request->validate(['name' => ['required', 'string', 'min:2', 'max:120']])['name'];
        InsurancePlan::create(['tenant_id' => $insurer->tenant_id, 'insurer_id' => $insurer->id, 'name' => $name]);

        return ApiResponse::success(self::insurer($insurer->load(['plans', 'prices'])), 201);
    }

    public function updatePlan(Request $request, string $planId): JsonResponse
    {
        $plan = InsurancePlan::query()->findOrFail($planId);
        $plan->fill($request->validate(['name' => ['sometimes', 'string', 'min:2', 'max:120'], 'active' => ['sometimes', 'boolean']]))->save();

        return ApiResponse::success(self::insurer(Insurer::query()->with(['plans', 'prices'])->findOrFail($plan->insurer_id)));
    }

    /** Substitui a tabela de preços da operadora (procedimentos = serviços do cadastro). */
    public function prices(Request $request, string $id): JsonResponse
    {
        $insurer = Insurer::query()->findOrFail($id);
        $prices = $request->validate(['prices' => ['present', 'array', 'max:500'], 'prices.*.product_id' => ['required', 'uuid', 'distinct'],
            'prices.*.price_cents' => ['required', 'integer', 'min:0'], 'prices.*.copay_cents' => ['nullable', 'integer', 'min:0'],
            'prices.*.tuss_code' => ['nullable', 'string', 'regex:/^\d{8}$/']], ['prices.*.tuss_code.regex' => 'O código TUSS tem 8 dígitos.'])['prices'];
        if (Product::query()->where('type', 'service')->whereIn('id', array_column($prices, 'product_id'))->count() !== count($prices)) {
            throw ValidationException::withMessages(['prices' => 'Use apenas serviços cadastrados.']);
        }
        foreach ($prices as $p) {
            if (($p['copay_cents'] ?? 0) > $p['price_cents']) {
                throw ValidationException::withMessages(['prices' => 'A coparticipação não pode passar do valor do procedimento.']);
            }
        }
        DB::transaction(function () use ($insurer, $prices) {
            InsurerPrice::query()->where('insurer_id', $insurer->id)->whereNotIn('product_id', array_column($prices, 'product_id'))->delete();
            foreach ($prices as $p) {
                InsurerPrice::query()->updateOrCreate(['insurer_id' => $insurer->id, 'product_id' => $p['product_id']],
                    ['tenant_id' => $insurer->tenant_id, 'price_cents' => $p['price_cents'], 'copay_cents' => $p['copay_cents'] ?? 0, 'tuss_code' => $p['tuss_code'] ?? null]);
            }
        });

        return ApiResponse::success(self::insurer($insurer->load(['plans', 'prices'])));
    }

    public function cards(string $id): JsonResponse
    {
        $patient = Patient::query()->findOrFail($id);

        return ApiResponse::success(PatientCard::query()->with('plan.insurer')->where('patient_id', $patient->id)->orderByDesc('active')->get()->map(fn (PatientCard $c) => self::card($c))->all());
    }

    /** Carteirinhas ativas do cliente (pessoa) para agendar por convênio. */
    public function cardsOfPerson(Request $request): JsonResponse
    {
        $personId = $request->validate(['person_id' => ['required', 'uuid']])['person_id'];
        $patient = Patient::query()->where('person_id', $personId)->first();

        return ApiResponse::success($patient === null ? [] : PatientCard::query()->with('plan.insurer')->where('patient_id', $patient->id)->where('active', true)->get()
            ->map(fn (PatientCard $c) => self::card($c))->all());
    }

    public function storeCard(Request $request, string $id): JsonResponse
    {
        $patient = Patient::query()->findOrFail($id);
        $data = $request->validate(['plan_id' => ['required', 'uuid'], 'number' => ['required', 'string', 'max:30'], 'valid_until' => ['nullable', 'date']]);
        InsurancePlan::query()->where('active', true)->findOrFail($data['plan_id']);
        $card = PatientCard::create($data + ['tenant_id' => $patient->tenant_id, 'patient_id' => $patient->id]);

        return ApiResponse::success(self::card($card->load('plan.insurer')), 201);
    }

    public function updateCard(Request $request, string $cardId): JsonResponse
    {
        $card = PatientCard::query()->findOrFail($cardId);
        $card->fill($request->validate(['number' => ['sometimes', 'string', 'max:30'], 'valid_until' => ['sometimes', 'nullable', 'date'], 'active' => ['sometimes', 'boolean']]))->save();

        return ApiResponse::success(self::card($card->load('plan.insurer')));
    }

    /** Conclui atendimento só de convênio (sem coparticipação): gera a guia. */
    public function conclude(string $appointmentId): JsonResponse
    {
        $claim = $this->insurance->concludeWithoutPayment(Appointment::query()->findOrFail($appointmentId));

        return ApiResponse::success($this->claim($claim), 201);
    }

    public function claims(Request $request): JsonResponse
    {
        $data = $request->validate(['insurer_id' => ['nullable', 'uuid'], 'status' => ['nullable', 'in:'.implode(',', array_keys(Claim::STATUSES))]]);
        $claims = Claim::query()->when($data['insurer_id'] ?? null, fn ($q, $v) => $q->where('insurer_id', $v))->when($data['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->orderByDesc('service_date')->limit(300)->get();

        return ApiResponse::success($claims->map(fn (Claim $c) => $this->claim($c))->all());
    }

    public function batches(): JsonResponse
    {
        return ApiResponse::success(ClaimBatch::query()->orderByDesc('number')->limit(100)->get()->map(fn (ClaimBatch $b) => $this->batch($b))->all());
    }

    public function storeBatch(Request $request): JsonResponse
    {
        $data = $request->validate(['insurer_id' => ['required', 'uuid'], 'until' => ['nullable', 'date']]);
        $batch = $this->insurance->batch(Insurer::query()->findOrFail($data['insurer_id']), $data['until'] ?? null);

        return ApiResponse::success($this->batch($batch, true), 201);
    }

    public function showBatch(string $id): JsonResponse
    {
        return ApiResponse::success($this->batch(ClaimBatch::query()->findOrFail($id), true));
    }

    public function settle(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['claims' => ['present', 'array'], 'claims.*.id' => ['required', 'uuid', 'distinct'], 'claims.*.paid_cents' => ['required', 'integer', 'min:0'],
            'claims.*.denial_reason' => ['nullable', 'string', 'max:255']]);

        return ApiResponse::success($this->batch($this->insurance->settle(ClaimBatch::query()->findOrFail($id), $data['claims']), true));
    }

    /** Planilha do lote (para conferir e lançar no portal da operadora). */
    public function export(string $id): StreamedResponse
    {
        $batch = ClaimBatch::query()->findOrFail($id);
        $rows = $this->batch($batch, true)['claims'];

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Data', 'Paciente', 'Carteirinha', 'Autorização', 'TUSS', 'Procedimento', 'Valor'], ';');
            foreach ($rows as $r) {
                fputcsv($out, [date('d/m/Y', strtotime($r['service_date'])), $r['patient'], $r['card_number'], $r['authorization'], $r['tuss_code'], $r['procedure'],
                    number_format($r['amount_cents'] / 100, 2, ',', '')], ';');
            }
            fclose($out);
        }, "lote-{$batch->number}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array<string, mixed> */
    private function insurerData(Request $request, bool $creating): array
    {
        return $request->validate([
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'min:2', 'max:120'], 'ans_code' => ['nullable', 'regex:/^\d{6}$/'],
            'document' => ['nullable', 'string', 'max:18'], 'person_id' => ['nullable', 'uuid'], 'payment_days' => ['nullable', 'integer', 'between:0,180'],
            'active' => ['sometimes', 'boolean'],
        ], ['ans_code.regex' => 'O registro ANS tem 6 dígitos.']);
    }

    /** @return array<string, mixed> */
    private static function insurer(Insurer $i): array
    {
        return $i->only(['id', 'person_id', 'name', 'ans_code', 'payment_days', 'active'])
            + ['plans' => $i->plans->map(fn (InsurancePlan $p) => $p->only(['id', 'name', 'active']))->all(),
                'prices' => $i->prices->map(fn (InsurerPrice $p) => $p->only(['product_id', 'price_cents', 'copay_cents', 'tuss_code']))->all()];
    }

    /** @return array<string, mixed> */
    private static function card(PatientCard $c): array
    {
        return $c->only(['id', 'patient_id', 'plan_id', 'number', 'active']) + ['valid_until' => $c->valid_until?->toDateString(),
            'plan' => $c->plan->name, 'insurer_id' => $c->plan->insurer_id, 'insurer' => $c->plan->insurer->name];
    }

    /** @return array<string, mixed> */
    private function claim(Claim $c): array
    {
        $appointment = Appointment::query()->with('product')->find($c->appointment_id);
        $card = PatientCard::query()->find($c->card_id);

        return $c->only(['id', 'insurer_id', 'appointment_id', 'batch_id', 'tuss_code', 'authorization', 'amount_cents', 'paid_cents', 'status', 'denial_reason'])
            + ['service_date' => $c->service_date->toDateString(), 'status_label' => Claim::STATUSES[$c->status], 'patient' => $appointment?->customer_name,
                'procedure' => $appointment?->product?->name, 'card_number' => $card?->number];
    }

    /** @return array<string, mixed> */
    private function batch(ClaimBatch $b, bool $withClaims = false): array
    {
        return $b->only(['id', 'insurer_id', 'number', 'status', 'total_cents', 'paid_cents', 'denied_cents', 'title_id'])
            + ['insurer' => Insurer::query()->whereKey($b->insurer_id)->value('name'), 'sent_at' => $b->sent_at->toIso8601String(), 'settled_at' => $b->settled_at?->toIso8601String()]
            + ($withClaims ? ['claims' => Claim::query()->where('batch_id', $b->id)->orderBy('service_date')->get()->map(fn (Claim $c) => $this->claim($c))->all()] : []);
    }
}
