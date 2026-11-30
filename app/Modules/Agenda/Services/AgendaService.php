<?php

namespace App\Modules\Agenda\Services;

use App\Modules\Agenda\Models\Appointment;
use App\Modules\Agenda\Models\Block;
use App\Modules\Agenda\Models\Professional;
use App\Modules\Agenda\Models\ProfessionalService;
use App\Modules\Agenda\Models\WorkingHour;
use App\Modules\Agenda\Notifications\AppointmentNotice;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Clinic\Services\InsuranceService;
use App\Modules\MasterData\Models\Person;
use App\Modules\MasterData\Models\Product;
use App\Modules\MasterData\Services\PriceResolver;
use App\Modules\Pet\Models\Pet;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Agenda: horários livres, agendar/remarcar sem conflito, situação do atendimento.
 *
 * Expediente e datas do dia são no fuso da empresa (tenants.timezone); no banco, tudo em UTC.
 */
class AgendaService
{
    /** Duração usada quando nem o serviço nem o profissional têm uma. */
    public const DEFAULT_DURATION = 30;

    /** Próximas situações permitidas (o "concluído" vem do fechamento no caixa). */
    private const FLOW = [
        'booked' => ['confirmed', 'arrived', 'canceled', 'no_show'],
        'confirmed' => ['arrived', 'canceled', 'no_show'],
        'arrived' => ['in_service', 'canceled'],
        'in_service' => ['ready'],   // pronto para buscar (ex.: banho e tosa); o fechamento no caixa conclui
        'ready' => [],
    ];

    public function __construct(private PriceResolver $prices) {}

    /** @return array{duration_minutes: int, price_cents: int} */
    public function terms(Professional $professional, Product $service): array
    {
        $own = ProfessionalService::query()->where('professional_id', $professional->id)->where('product_id', $service->id)->first();
        if ($own === null) {
            throw ValidationException::withMessages(['product_id' => "{$professional->name} não faz o serviço {$service->name}."]);
        }

        return [
            'duration_minutes' => $own->duration_minutes ?: ($service->duration_minutes ?: self::DEFAULT_DURATION),
            'price_cents' => $own->price_cents ?? $this->prices->priceFor($service)['price_cents'],
        ];
    }

    /**
     * Intervalos do expediente num dia (data local), em UTC.
     *
     * @return list<array{0: Carbon, 1: Carbon}>
     */
    public function windows(Professional $professional, string $date, string $timezone): array
    {
        $day = Carbon::parse($date, $timezone)->startOfDay();

        return WorkingHour::query()->where('professional_id', $professional->id)->where('weekday', $day->dayOfWeek)->orderBy('starts')->get()
            ->map(fn (WorkingHour $h) => [Carbon::parse("{$date} {$h->starts}", $timezone)->utc(), Carbon::parse("{$date} {$h->ends}", $timezone)->utc()])->all();
    }

    /**
     * Períodos ocupados (agendamentos ativos e bloqueios) que tocam o intervalo.
     *
     * @return Collection<int, array{0: Carbon, 1: Carbon}>
     */
    public function busy(Professional $professional, Carbon $from, Carbon $to, ?string $exceptId = null): Collection
    {
        $appointments = Appointment::query()->where('professional_id', $professional->id)->whereIn('status', Appointment::ACTIVE)
            ->where('starts_at', '<', $to)->where('ends_at', '>', $from)->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))->get(['starts_at', 'ends_at']);
        $blocks = Block::query()->where('professional_id', $professional->id)->where('starts_at', '<', $to)->where('ends_at', '>', $from)->get(['starts_at', 'ends_at']);

        return $appointments->concat($blocks)->map(fn ($m) => [$m->starts_at, $m->ends_at])->values();
    }

    /**
     * Horários livres para o serviço no dia: cabem no expediente, não batem com nada e ainda não passaram.
     *
     * @return list<string> inícios em ISO 8601 (UTC)
     */
    public function availability(Tenant $tenant, Professional $professional, Product $service, string $date): array
    {
        $duration = $this->terms($professional, $service)['duration_minutes'];
        $step = max(5, (int) ($tenant->agenda_slot_minutes ?: 15));
        $slots = [];
        foreach ($this->windows($professional, $date, $tenant->timezone ?: 'America/Sao_Paulo') as [$open, $close]) {
            $busy = $this->busy($professional, $open, $close);
            for ($start = $open->copy(); $start->copy()->addMinutes($duration)->lte($close); $start->addMinutes($step)) {
                $end = $start->copy()->addMinutes($duration);
                if ($start->lt(now()) || $busy->contains(fn ($b) => $b[0]->lt($end) && $b[1]->gt($start))) {
                    continue;
                }
                $slots[] = $start->toIso8601String();
            }
        }

        return $slots;
    }

    /**
     * Agenda ou remarca. Fora do expediente só com $outsideHours (encaixe); conflito nunca.
     *
     * @param  array{professional_id: string, product_id: string, starts_at: string, customer_id?: ?string, customer_name?: ?string,
     *               customer_phone?: ?string, customer_email?: ?string, notes?: ?string, price_cents?: ?int, outside_hours?: bool, source?: string,
     *               card_id?: ?string, authorization?: ?string, pet_id?: ?string}  $data
     */
    public function save(Tenant $tenant, array $data, ?Appointment $appointment = null): Appointment
    {
        if ($appointment !== null && ! in_array($appointment->status, ['booked', 'confirmed'], true)) {
            throw ValidationException::withMessages(['appointment' => 'Só é possível remarcar agendamentos ainda não atendidos.']);
        }
        $professional = Professional::query()->where('active', true)->find($data['professional_id'])
            ?? throw ValidationException::withMessages(['professional_id' => 'Profissional não encontrado ou inativo.']);
        $service = Product::query()->where('active', true)->where('type', 'service')->find($data['product_id'])
            ?? throw ValidationException::withMessages(['product_id' => 'Serviço não encontrado.']);
        $terms = $this->terms($professional, $service);
        $start = Carbon::parse($data['starts_at'])->utc()->startOfMinute();
        $end = $start->copy()->addMinutes($terms['duration_minutes']);
        // Pet (módulo Pet): o cliente é o tutor do pet.
        $pet = ! empty($data['pet_id']) ? (Pet::query()->whereNull('deceased_on')->find($data['pet_id']) ?? throw ValidationException::withMessages(['pet_id' => 'Pet não encontrado.'])) : null;
        if ($pet !== null && isset($data['customer_id']) && $data['customer_id'] !== $pet->tutor_id) {
            throw ValidationException::withMessages(['pet_id' => 'Este pet não é deste cliente.']);
        }
        $customer = isset($data['customer_id']) || $pet !== null ? Person::query()->find($data['customer_id'] ?? $pet->tutor_id) : null;
        $name = trim((string) ($customer?->name ?? $data['customer_name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessages(['customer_name' => 'Informe o cliente.']);
        }
        if ($appointment === null && $start->lt(now()->subMinutes(5))) {
            throw ValidationException::withMessages(['starts_at' => 'Esse horário já passou.']);
        }
        // Convênio (Clínicas 13B): o preço é o da operadora e o paciente paga só a coparticipação.
        $insurance = ['card_id' => null, 'authorization' => null, 'insurer_price_cents' => null];
        if (! empty($data['card_id'])) {
            $insurance = app(InsuranceService::class)->appointmentTerms($data['card_id'], $customer?->id, $service->id, $start) + ['authorization' => $data['authorization'] ?? null];
            $terms['price_cents'] = $insurance['price_cents'];
            unset($insurance['price_cents']);
        }

        return DB::transaction(function () use ($tenant, $data, $appointment, $professional, $service, $terms, $start, $end, $customer, $name, $insurance, $pet) {
            // Uma fila por profissional: dois agendamentos simultâneos não pegam o mesmo horário.
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['agenda:'.$professional->id]);
            if (! ($data['outside_hours'] ?? false)) {
                $timezone = $tenant->timezone ?: 'America/Sao_Paulo';
                $date = $start->copy()->setTimezone($timezone)->toDateString();
                $fits = collect($this->windows($professional, $date, $timezone))->contains(fn ($w) => $w[0]->lte($start) && $w[1]->gte($end));
                if (! $fits) {
                    throw ValidationException::withMessages(['starts_at' => "Fora do expediente de {$professional->name}. Marque como encaixe para agendar assim mesmo."]);
                }
            }
            $clash = $this->busy($professional, $start, $end, $appointment?->id)->first();
            if ($clash !== null) {
                $timezone = $tenant->timezone ?: 'America/Sao_Paulo';
                throw ValidationException::withMessages(['starts_at' => "{$professional->name} já está ocupado(a) das {$clash[0]->copy()->setTimezone($timezone)->format('H:i')} às {$clash[1]->copy()->setTimezone($timezone)->format('H:i')}."]);
            }
            $values = [
                'professional_id' => $professional->id, 'branch_id' => $professional->branch_id, 'product_id' => $service->id, 'starts_at' => $start, 'ends_at' => $end,
                'customer_id' => $customer?->id, 'customer_name' => mb_substr($name, 0, 120), 'customer_phone' => $data['customer_phone'] ?? $customer?->phone,
                'customer_email' => $data['customer_email'] ?? $customer?->email,
                'notes' => $data['notes'] ?? null, 'price_cents' => $insurance['card_id'] ? $terms['price_cents'] : ($data['price_cents'] ?? $terms['price_cents']),
            ] + $insurance + ['pet_id' => $pet?->id];
            if ($appointment === null) {
                return Appointment::create($values + ['tenant_id' => $tenant->id, 'status' => 'booked', 'source' => $data['source'] ?? 'internal', 'user_id' => Auth::id()]);
            }
            $appointment->forceFill($values)->save();

            return $appointment;
        });
    }

    /** Muda a situação (confirmar, chegou, em atendimento, cancelar com motivo, não compareceu). */
    public function transition(Appointment $appointment, string $status, ?string $reason = null): Appointment
    {
        if (! in_array($status, self::FLOW[$appointment->status] ?? [], true)) {
            throw ValidationException::withMessages(['status' => 'Mudança de situação não permitida para este agendamento.']);
        }
        if ($status === 'canceled' && trim((string) $reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Informe o motivo do cancelamento.']);
        }
        $appointment->forceFill(['status' => $status, 'cancel_reason' => $status === 'canceled' ? mb_substr((string) $reason, 0, 255) : null]
            + ($status === 'ready' ? ['ready_at' => now()] : []))->save();
        if ($status === 'ready' && $appointment->customer_email) {
            Notification::route('mail', $appointment->customer_email)->notify(new AppointmentNotice($appointment->id, 'ready'));
        }
        if ($status === 'canceled') {
            AuditService::record('appointment.canceled', null, [], ['appointment_id' => $appointment->id, 'reason' => $reason]);
        }

        return $appointment;
    }
}
