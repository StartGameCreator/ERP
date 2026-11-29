<?php

namespace App\Modules\Agenda\Services;

use App\Modules\Agenda\Models\Appointment;
use App\Modules\Agenda\Models\Professional;
use App\Modules\Agenda\Models\ProfessionalService;
use App\Modules\Agenda\Notifications\AppointmentNotice;
use App\Modules\MasterData\Models\Product;
use App\Modules\MasterData\Services\PriceResolver;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Agendamento online pelo cliente (link público da filial): serviços e profissionais que atendem online,
 * horários livres dentro da antecedência e do limite de dias, reserva, consulta e cancelamento pelo código.
 */
class OnlineBooking
{
    public const DEFAULTS = ['min_notice_minutes' => 60, 'max_days' => 30, 'cancel_until_minutes' => 120];

    public function __construct(private AgendaService $agenda, private PriceResolver $prices) {}

    /** @return array{min_notice_minutes: int, max_days: int, cancel_until_minutes: int} */
    public static function rules(Tenant $tenant): array
    {
        return array_map('intval', array_intersect_key(($tenant->agenda_booking ?? []) + self::DEFAULTS, self::DEFAULTS));
    }

    /** @return Collection<int, Professional> */
    public function professionals(Branch $branch): Collection
    {
        return Professional::query()->with('services')->where('branch_id', $branch->id)->where('active', true)->where('online', true)->orderBy('position')->orderBy('name')->get();
    }

    /** @return array<string, mixed> */
    public function page(Tenant $tenant, Branch $branch): array
    {
        $professionals = $this->professionals($branch);
        $ids = $professionals->flatMap(fn (Professional $p) => $p->services->pluck('product_id'))->unique()->values();
        $services = Product::query()->where('active', true)->where('type', 'service')->whereIn('id', $ids)->orderBy('name')->get();

        return [
            'company' => $tenant->trade_name ?: $tenant->legal_name, 'branch' => ['name' => $branch->name, 'city' => $branch->address['city'] ?? null, 'uf' => $branch->uf],
            'timezone' => $tenant->timezone ?: 'America/Sao_Paulo', 'rules' => self::rules($tenant),
            'services' => $services->map(fn (Product $p) => ['id' => $p->id, 'name' => $p->name, 'description' => $p->description,
                'duration_minutes' => $p->duration_minutes ?: AgendaService::DEFAULT_DURATION, 'price_cents' => $this->prices->priceFor($p)['price_cents']])->all(),
            'professionals' => $professionals->map(fn (Professional $p) => ['id' => $p->id, 'name' => $p->name, 'service_ids' => $p->services->pluck('product_id')->all()])->all(),
        ];
    }

    /**
     * Horários livres para o serviço: de um profissional ou de qualquer um (o primeiro livre em cada horário).
     *
     * @return list<array{starts_at: string, professional_id: string, professional: string}>
     */
    public function slots(Tenant $tenant, Branch $branch, string $productId, string $date, ?string $professionalId): array
    {
        [$from, $until] = $this->window($tenant);
        $service = Product::query()->where('active', true)->where('type', 'service')->findOrFail($productId);
        $slots = [];
        foreach ($this->candidates($branch, $service, $professionalId) as $professional) {
            foreach ($this->agenda->availability($tenant, $professional, $service, $date) as $start) {
                $at = Carbon::parse($start);
                if ($at->lt($from) || $at->gt($until) || isset($slots[$start])) {
                    continue;
                }
                $slots[$start] = ['starts_at' => $start, 'professional_id' => $professional->id, 'professional' => $professional->name];
            }
        }
        ksort($slots);

        return array_values($slots);
    }

    /** @param  array{product_id: string, professional_id?: ?string, starts_at: string, name: string, phone: string, email?: ?string, notes?: ?string}  $data */
    public function book(Tenant $tenant, Branch $branch, array $data): Appointment
    {
        [$from, $until] = $this->window($tenant);
        $start = Carbon::parse($data['starts_at'])->utc();
        if ($start->lt($from) || $start->gt($until)) {
            throw ValidationException::withMessages(['starts_at' => 'Escolha um horário entre '.$from->copy()->setTimezone($tenant->timezone ?: 'America/Sao_Paulo')->format('d/m H:i').' e '.$until->copy()->setTimezone($tenant->timezone ?: 'America/Sao_Paulo')->format('d/m').'.']);
        }
        $service = Product::query()->where('active', true)->where('type', 'service')->find($data['product_id'])
            ?? throw ValidationException::withMessages(['product_id' => 'Serviço não encontrado.']);
        $last = null;
        foreach ($this->candidates($branch, $service, $data['professional_id'] ?? null) as $professional) {
            try {
                $appointment = $this->agenda->save($tenant, [
                    'professional_id' => $professional->id, 'product_id' => $service->id, 'starts_at' => $start->toIso8601String(), 'customer_name' => $data['name'],
                    'customer_phone' => $data['phone'], 'customer_email' => $data['email'] ?? null, 'notes' => $data['notes'] ?? null, 'source' => 'online',
                ]);
                $appointment->forceFill(['public_token' => Str::random(32)])->save();
                if (! empty($data['email'])) {
                    Notification::route('mail', $data['email'])->notify(new AppointmentNotice($appointment->id, 'booked'));
                }

                return $appointment;
            } catch (ValidationException $e) {
                $last = $e; // horário ocupado ou fora do expediente deste profissional: tenta o próximo
            }
        }

        throw $last ?? ValidationException::withMessages(['professional_id' => 'Nenhum profissional faz este serviço online.']);
    }

    /** O cliente cancela pelo link, até o limite de antecedência. */
    public function cancel(Tenant $tenant, Appointment $appointment): Appointment
    {
        $limit = self::rules($tenant)['cancel_until_minutes'];
        if (! in_array($appointment->status, ['booked', 'confirmed'], true)) {
            throw ValidationException::withMessages(['appointment' => 'Este agendamento não pode mais ser cancelado.']);
        }
        if ($appointment->starts_at->copy()->subMinutes($limit)->lt(now())) {
            throw ValidationException::withMessages(['appointment' => "Cancelamento pelo link só até {$limit} minutos antes. Fale com o estabelecimento."]);
        }
        $this->agenda->transition($appointment, 'canceled', 'Cancelado pelo cliente (link)');
        if ($appointment->customer_email) {
            Notification::route('mail', $appointment->customer_email)->notify(new AppointmentNotice($appointment->id, 'canceled'));
        }

        return $appointment;
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function window(Tenant $tenant): array
    {
        $rules = self::rules($tenant);

        return [now()->addMinutes($rules['min_notice_minutes']), now()->addDays($rules['max_days'])->endOfDay()];
    }

    /** @return Collection<int, Professional> */
    private function candidates(Branch $branch, Product $service, ?string $professionalId): Collection
    {
        $offering = ProfessionalService::query()->where('product_id', $service->id)->pluck('professional_id')->all();

        return $this->professionals($branch)->filter(fn (Professional $p) => in_array($p->id, $offering, true) && ($professionalId === null || $p->id === $professionalId))->values();
    }
}
