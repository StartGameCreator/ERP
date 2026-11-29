<?php

namespace App\Modules\Pet\Http\Controllers;

use App\Modules\Agenda\Http\Controllers\AgendaController;
use App\Modules\Agenda\Models\Appointment;
use App\Modules\Pet\Models\Pet;
use App\Modules\Pet\Models\PetRecord;
use App\Modules\Pet\Services\PetService;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Pets e tutores, prontuário veterinário, carteira de vacinação e vacinas a vencer. */
class PetController
{
    public function __construct(private PetService $pets, private TenantContext $context) {}

    /** Busca por nome do pet, do tutor ou telefone; ou os pets de um tutor (para agendar). */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:60'], 'tutor_id' => ['nullable', 'uuid']]);
        $q = trim((string) ($data['q'] ?? ''));
        $like = '%'.addcslashes($q, '%_\\').'%';
        $digits = preg_replace('/\D/', '', $q);
        $pets = Pet::query()->with('tutor')->join('people', 'people.id', '=', 'pets.tutor_id')
            ->when($data['tutor_id'] ?? null, fn ($w, $v) => $w->where('pets.tutor_id', $v)->whereNull('pets.deceased_on'))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('pets.name', 'ilike', $like)->orWhere('people.name', 'ilike', $like)
                ->when(strlen($digits) >= 4, fn ($y) => $y->orWhere('people.phone', 'like', "%{$digits}%")->orWhere('pets.microchip', $digits))))
            ->orderBy('pets.name')->select('pets.*')->limit(50)->get();

        return ApiResponse::success($pets->map(fn (Pet $p) => self::summary($p))->all());
    }

    public function store(Request $request): JsonResponse
    {
        return ApiResponse::success($this->detail($request, $this->pets->save($this->context->tenant(), $this->validated($request, true))), 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return ApiResponse::success($this->detail($request, Pet::query()->with('tutor')->findOrFail($id)));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $pet = Pet::query()->with('tutor')->findOrFail($id);

        return ApiResponse::success($this->detail($request, $this->pets->save($this->context->tenant(), $this->validated($request, false), $pet)));
    }

    public function storeRecord(Request $request, string $id): JsonResponse
    {
        $pet = Pet::query()->findOrFail($id);
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(PetRecord::KINDS))], 'performed_on' => ['nullable', 'date', 'before_or_equal:today'],
            'next_due_on' => ['nullable', 'date'], 'appointment_id' => ['nullable', 'uuid'], 'body' => ['required', 'array'],
            'body.text' => ['nullable', 'string', 'max:10000'], 'body.product' => ['nullable', 'string', 'max:120'], 'body.batch' => ['nullable', 'string', 'max:40'],
            'body.items' => ['nullable', 'array', 'max:30'], 'body.weight_kg' => ['nullable', 'numeric', 'between:0.01,999'],
        ]);

        return ApiResponse::success(self::record($this->pets->addRecord($this->context->tenant(), $pet, $request->user(), $data)), 201);
    }

    /** Vacinas e vermífugos com a próxima dose nos próximos N dias (ou atrasadas), para avisar os tutores. */
    public function due(Request $request): JsonResponse
    {
        $days = (int) ($request->validate(['days' => ['nullable', 'integer', 'between:1,180']])['days'] ?? 30);
        $latest = PetRecord::query()->whereIn('kind', ['vaccine', 'deworming'])->whereNotNull('next_due_on')->get()
            ->groupBy(fn (PetRecord $r) => $r->pet_id.'|'.mb_strtolower($r->body['product'] ?? ''))->map(fn ($g) => $g->sortByDesc('performed_on')->first());
        $due = $latest->filter(fn (PetRecord $r) => $r->next_due_on->lte(today()->addDays($days)))->sortBy('next_due_on')->values();
        $pets = Pet::query()->with('tutor')->whereIn('id', $due->pluck('pet_id'))->whereNull('deceased_on')->get()->keyBy('id');

        return ApiResponse::success($due->filter(fn (PetRecord $r) => isset($pets[$r->pet_id]))->map(fn (PetRecord $r) => [
            'record_id' => $r->id, 'kind' => $r->kind, 'product' => $r->body['product'] ?? null, 'next_due_on' => $r->next_due_on->toDateString(),
            'overdue' => $r->next_due_on->lt(today()), 'pet' => self::summary($pets[$r->pet_id]),
        ])->values()->all());
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $creating): array
    {
        return $request->validate([
            'tutor_id' => ['nullable', 'uuid'], 'tutor' => ['nullable', 'array'], 'tutor.name' => ['nullable', 'string', 'max:200'], 'tutor.phone' => ['nullable', 'string', 'max:20'],
            'tutor.email' => ['nullable', 'email', 'max:160'],
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'min:1', 'max:80'], 'species' => [$creating ? 'required' : 'sometimes', Rule::in(array_keys(Pet::SPECIES))],
            'breed' => ['nullable', 'string', 'max:80'], 'sex' => ['nullable', Rule::in(['male', 'female'])], 'birth_date' => ['nullable', 'date', 'before_or_equal:today'],
            'neutered' => ['sometimes', 'boolean'], 'color' => ['nullable', 'string', 'max:60'], 'size' => ['nullable', Rule::in(array_keys(Pet::SIZES))],
            'microchip' => ['nullable', 'regex:/^\d{9,20}$/'], 'weight_kg' => ['nullable', 'numeric', 'between:0.01,999'], 'allergies' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'], 'deceased_on' => ['nullable', 'date', 'before_or_equal:today'],
        ], ['microchip.regex' => 'O microchip tem só números (normalmente 15).']);
    }

    /** @return array<string, mixed> */
    public static function summary(Pet $p): array
    {
        return $p->only(['id', 'tutor_id', 'name', 'species', 'breed', 'sex', 'neutered', 'color', 'size', 'microchip', 'allergies', 'notes'])
            + ['birth_date' => $p->birth_date?->toDateString(), 'deceased_on' => $p->deceased_on?->toDateString(), 'weight_kg' => $p->weight_kg !== null ? (string) $p->weight_kg : null,
                'tutor' => $p->tutor?->only(['id', 'name', 'phone', 'email'])];
    }

    /** @return array<string, mixed> */
    private function detail(Request $request, Pet $p): array
    {
        $records = PetRecord::query()->where('pet_id', $p->id)->orderByDesc('performed_on')->orderByDesc('created_at')->get();
        $clinical = (bool) $request->user()?->hasPermission('pet.records');

        return self::summary($p) + [
            // A equipe (banho/tosa) vê vacinas e os próprios registros; o prontuário clínico completo é do veterinário.
            'records' => $records->filter(fn (PetRecord $r) => $clinical || in_array($r->kind, ['vaccine', 'deworming', 'grooming', 'note'], true))->map(fn (PetRecord $r) => self::record($r))->values()->all(),
            'appointments' => Appointment::query()->with(['product', 'pet'])->where('pet_id', $p->id)->orderByDesc('starts_at')->limit(20)->get()
                ->map(fn (Appointment $a) => AgendaController::present($a))->all(),
        ];
    }

    /** @return array<string, mixed> */
    private static function record(PetRecord $r): array
    {
        return $r->only(['id', 'pet_id', 'professional_id', 'appointment_id', 'kind', 'body', 'signature', 'author_id'])
            + ['kind_label' => PetRecord::KINDS[$r->kind], 'performed_on' => $r->performed_on->toDateString(), 'next_due_on' => $r->next_due_on?->toDateString(),
                'created_at' => $r->created_at->toIso8601String()];
    }
}
