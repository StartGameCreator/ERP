<?php

namespace App\Modules\Agenda\Http\Controllers;

use App\Models\User;
use App\Modules\Agenda\Models\Block;
use App\Modules\Agenda\Models\Professional;
use App\Modules\Agenda\Models\ProfessionalService;
use App\Modules\Agenda\Models\WorkingHour;
use App\Modules\Agenda\Services\OnlineBooking;
use App\Modules\MasterData\Models\Product;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Tenant;
use App\Modules\Tenants\Services\BrandLinks;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Configuração da agenda: profissionais, expediente, serviços de cada um, bloqueios, duração dos serviços e intervalo. */
class AgendaSettingsController
{
    public function __construct(private TenantContext $context) {}

    public function professionals(Request $request): JsonResponse
    {
        $branchId = $request->validate(['branch_id' => ['required', 'uuid']])['branch_id'];

        return ApiResponse::success(Professional::query()->with(['hours', 'services'])->where('branch_id', $branchId)->orderBy('position')->orderBy('name')->get()
            ->map(fn (Professional $p) => self::present($p))->all());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['branch_id' => ['required', 'uuid'], 'name' => ['required', 'string', 'min:2', 'max:120'],
            'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'], 'user_id' => ['nullable', 'uuid', Rule::exists('users', 'id')->where('tenant_id', $this->context->tenantId())]]);
        Branch::query()->findOrFail($data['branch_id']);
        $professional = Professional::create($data + ['tenant_id' => $this->context->tenantId(), 'color' => $data['color'] ?? '#2563eb']);
        // Expediente inicial: segunda a sábado, 9h às 18h (ajustável).
        foreach (range(1, 6) as $weekday) {
            WorkingHour::create(['tenant_id' => $professional->tenant_id, 'professional_id' => $professional->id, 'weekday' => $weekday, 'starts' => '09:00', 'ends' => '18:00']);
        }

        return ApiResponse::success(self::present($professional->load(['hours', 'services'])), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $professional = Professional::query()->findOrFail($id);
        $professional->fill($request->validate(['name' => ['sometimes', 'string', 'min:2', 'max:120'], 'color' => ['sometimes', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'active' => ['sometimes', 'boolean'], 'online' => ['sometimes', 'boolean'],
            'council' => ['sometimes', 'nullable', 'string', 'max:10'], 'council_number' => ['sometimes', 'nullable', 'string', 'max:20'], 'council_uf' => ['sometimes', 'nullable', 'string', 'size:2'],
            'specialty' => ['sometimes', 'nullable', 'string', 'max:80'],
            'user_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('users', 'id')->where('tenant_id', $this->context->tenantId())], 'position' => ['sometimes', 'integer', 'between:0,999']]))->save();

        return ApiResponse::success(self::present($professional->load(['hours', 'services'])));
    }

    /** Substitui o expediente semanal (vários intervalos por dia permitem pausa para almoço). */
    public function hours(Request $request, string $id): JsonResponse
    {
        $professional = Professional::query()->findOrFail($id);
        $hours = $request->validate(['hours' => ['present', 'array', 'max:50'], 'hours.*.weekday' => ['required', 'integer', 'between:0,6'],
            'hours.*.starts' => ['required', 'date_format:H:i'], 'hours.*.ends' => ['required', 'date_format:H:i']])['hours'];
        foreach (collect($hours)->groupBy('weekday') as $weekday => $day) {
            $sorted = $day->sortBy('starts')->values();
            foreach ($sorted as $i => $h) {
                if ($h['ends'] <= $h['starts']) {
                    throw ValidationException::withMessages(['hours' => 'O fim de cada intervalo precisa ser depois do início.']);
                }
                if ($i > 0 && $h['starts'] < $sorted[$i - 1]['ends']) {
                    throw ValidationException::withMessages(['hours' => 'Há intervalos sobrepostos no mesmo dia.']);
                }
            }
        }
        DB::transaction(function () use ($professional, $hours) {
            WorkingHour::query()->where('professional_id', $professional->id)->delete();
            foreach ($hours as $h) {
                WorkingHour::create(['tenant_id' => $professional->tenant_id, 'professional_id' => $professional->id] + $h);
            }
        });

        return ApiResponse::success(self::present($professional->load(['hours', 'services'])));
    }

    /** Serviços que o profissional faz (com duração e preço próprios opcionais). */
    public function services(Request $request, string $id): JsonResponse
    {
        $professional = Professional::query()->findOrFail($id);
        $services = $request->validate(['services' => ['present', 'array', 'max:200'], 'services.*.product_id' => ['required', 'uuid', 'distinct'],
            'services.*.duration_minutes' => ['nullable', 'integer', 'between:5,720'], 'services.*.price_cents' => ['nullable', 'integer', 'min:0']])['services'];
        $valid = Product::query()->where('type', 'service')->whereIn('id', array_column($services, 'product_id'))->pluck('id')->all();
        if (count($valid) !== count($services)) {
            throw ValidationException::withMessages(['services' => 'Escolha apenas serviços cadastrados (tipo serviço).']);
        }
        DB::transaction(function () use ($professional, $services) {
            ProfessionalService::query()->where('professional_id', $professional->id)->whereNotIn('product_id', array_column($services, 'product_id'))->delete();
            foreach ($services as $s) {
                ProfessionalService::query()->updateOrCreate(['professional_id' => $professional->id, 'product_id' => $s['product_id']],
                    ['tenant_id' => $professional->tenant_id, 'duration_minutes' => $s['duration_minutes'] ?? null, 'price_cents' => $s['price_cents'] ?? null]);
            }
        });

        return ApiResponse::success(self::present($professional->load(['hours', 'services'])));
    }

    public function blocks(Request $request, string $id): JsonResponse
    {
        $professional = Professional::query()->findOrFail($id);
        $data = $request->validate(['from' => ['nullable', 'date']]);
        $from = isset($data['from']) ? Carbon::parse($data['from']) : now()->startOfDay();

        return ApiResponse::success(Block::query()->where('professional_id', $professional->id)->where('ends_at', '>', $from)->orderBy('starts_at')->limit(100)->get()
            ->map(fn (Block $b) => $b->only(['id', 'reason']) + ['starts_at' => $b->starts_at->toIso8601String(), 'ends_at' => $b->ends_at->toIso8601String()])->all());
    }

    public function storeBlock(Request $request, string $id): JsonResponse
    {
        $professional = Professional::query()->findOrFail($id);
        $data = $request->validate(['starts_at' => ['required', 'date'], 'ends_at' => ['required', 'date', 'after:starts_at'], 'reason' => ['nullable', 'string', 'max:120']]);
        $block = Block::create(['tenant_id' => $professional->tenant_id, 'professional_id' => $professional->id, 'starts_at' => Carbon::parse($data['starts_at'])->utc(),
            'ends_at' => Carbon::parse($data['ends_at'])->utc(), 'reason' => $data['reason'] ?? null, 'user_id' => Auth::id()]);

        return ApiResponse::success($block->only(['id', 'reason']) + ['starts_at' => $block->starts_at->toIso8601String(), 'ends_at' => $block->ends_at->toIso8601String()], 201);
    }

    /** Remove um bloqueio (libera o horário de novo). */
    public function destroyBlock(string $blockId): JsonResponse
    {
        Block::query()->findOrFail($blockId)->delete();

        return ApiResponse::success(['deleted' => true]);
    }

    public function serviceDuration(Request $request, string $productId): JsonResponse
    {
        $minutes = (int) $request->validate(['duration_minutes' => ['required', 'integer', 'between:5,720']])['duration_minutes'];
        $product = Product::query()->where('type', 'service')->findOrFail($productId);
        $product->forceFill(['duration_minutes' => $minutes])->save();

        return ApiResponse::success(['id' => $product->id, 'duration_minutes' => $minutes]);
    }

    /** Usuários da empresa, para ligar ao profissional (assinatura do prontuário e "minha agenda"). */
    public function users(): JsonResponse
    {
        return ApiResponse::success(User::query()->where('tenant_id', $this->context->tenantId())->orderBy('name')->get(['id', 'name', 'email'])->all());
    }

    public function slot(Request $request): JsonResponse
    {
        $minutes = (int) $request->validate(['slot_minutes' => ['required', 'integer', 'in:5,10,15,20,30,60']])['slot_minutes'];
        Tenant::query()->findOrFail($this->context->tenantId())->forceFill(['agenda_slot_minutes' => $minutes])->save();

        return ApiResponse::success(['slot_minutes' => $minutes]);
    }

    /** Agendamento online da filial: link, regras (antecedência, dias, cancelamento) e lembrete por e-mail. */
    public function online(Request $request): JsonResponse
    {
        $branch = Branch::query()->findOrFail($request->validate(['branch_id' => ['required', 'uuid']])['branch_id']);

        return ApiResponse::success($this->onlineState($branch));
    }

    public function saveOnline(Request $request): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => ['required', 'uuid'], 'enabled' => ['required', 'boolean'], 'slug' => ['nullable', 'string', 'regex:/^[a-z0-9](?:[a-z0-9-]{1,38}[a-z0-9])$/'],
            'min_notice_minutes' => ['nullable', 'integer', 'between:0,10080'], 'max_days' => ['nullable', 'integer', 'between:1,365'],
            'cancel_until_minutes' => ['nullable', 'integer', 'between:0,10080'], 'reminder_hours' => ['nullable', 'integer', 'between:0,168'],
        ], ['slug.regex' => 'Use de 3 a 40 letras minúsculas, números e hífens (sem começar ou terminar com hífen).']);
        $branch = Branch::query()->findOrFail($data['branch_id']);
        $slug = null;
        if ($data['enabled']) {
            $slug = $data['slug'] ?? $branch->agenda_booking_slug ?? Str::slug(Str::limit(($this->context->tenant()->trade_name ?: 'agenda').' '.$branch->name, 30, '')).'-'.Str::lower(Str::random(4));
        }
        try {
            DB::transaction(fn () => $branch->forceFill(['agenda_booking_slug' => $slug])->save());
        } catch (UniqueConstraintViolationException) {
            // O índice único vale para todas as empresas (o link é público), inclusive as que o RLS não mostra.
            throw ValidationException::withMessages(['slug' => 'Este endereço já está em uso. Escolha outro.']);
        }
        DB::transaction(function () use ($data) {
            $tenant = Tenant::query()->findOrFail($this->context->tenantId());
            $rules = array_filter(array_intersect_key($data, OnlineBooking::DEFAULTS), fn ($v) => $v !== null) + OnlineBooking::rules($tenant);
            $tenant->forceFill(['agenda_booking' => $rules, 'agenda_reminder_hours' => $data['reminder_hours'] ?? $tenant->agenda_reminder_hours])->save();
        });

        return ApiResponse::success($this->onlineState($branch->fresh()));
    }

    /** @return array<string, mixed> */
    private function onlineState(Branch $branch): array
    {
        $tenant = Tenant::query()->findOrFail($this->context->tenantId());

        return ['enabled' => $branch->agenda_booking_slug !== null, 'slug' => $branch->agenda_booking_slug,
            'url' => $branch->agenda_booking_slug ? app(BrandLinks::class)->frontendUrl($tenant->reseller_id).'/agendar/'.$branch->agenda_booking_slug : null,
            'reminder_hours' => (int) $tenant->agenda_reminder_hours] + OnlineBooking::rules($tenant);
    }

    /** @return array<string, mixed> */
    private static function present(Professional $p): array
    {
        return $p->only(['id', 'branch_id', 'user_id', 'name', 'color', 'active', 'online', 'position', 'council', 'council_number', 'council_uf', 'specialty']) + [
            'hours' => $p->hours->map(fn (WorkingHour $h) => ['weekday' => $h->weekday, 'starts' => substr($h->starts, 0, 5), 'ends' => substr($h->ends, 0, 5)])->all(),
            'services' => $p->services->map(fn (ProfessionalService $s) => $s->only(['product_id', 'duration_minutes', 'price_cents']))->all(),
        ];
    }
}
