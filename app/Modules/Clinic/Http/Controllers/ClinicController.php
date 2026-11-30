<?php

namespace App\Modules\Clinic\Http\Controllers;

use App\Modules\Agenda\Http\Controllers\AgendaController;
use App\Modules\Agenda\Models\Appointment;
use App\Modules\Clinic\Models\ClinicalRecord;
use App\Modules\Clinic\Models\Patient;
use App\Modules\Clinic\Services\ClinicService;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Pacientes (recepção) e prontuário (profissional de saúde, com acesso auditado). */
class ClinicController
{
    public function __construct(private ClinicService $clinic, private TenantContext $context) {}

    public function index(Request $request): JsonResponse
    {
        $q = trim((string) ($request->validate(['q' => ['nullable', 'string', 'max:60']])['q'] ?? ''));
        $digits = preg_replace('/\D/', '', $q);
        $patients = Patient::query()->with('person')->join('people', 'people.id', '=', 'clinic_patients.person_id')
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('people.name', 'ilike', '%'.addcslashes($q, '%_\\').'%')
                ->orWhere('clinic_patients.social_name', 'ilike', '%'.addcslashes($q, '%_\\').'%')
                ->when(strlen($digits) >= 4, fn ($y) => $y->orWhere('people.document', 'like', "{$digits}%")->orWhere('people.phone', 'like', "%{$digits}%"))))
            ->orderBy('people.name')->select('clinic_patients.*')->limit(50)->get();

        return ApiResponse::success($patients->map(fn (Patient $p) => $this->summary($p))->all());
    }

    public function store(Request $request): JsonResponse
    {
        $patient = $this->clinic->savePatient($this->context->tenant(), $this->validated($request, true), null, $this->canSeeHealth($request));

        return ApiResponse::success($this->detail($request, $patient), 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return ApiResponse::success($this->detail($request, Patient::query()->with('person')->findOrFail($id)));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $patient = Patient::query()->with('person')->findOrFail($id);
        $patient = $this->clinic->savePatient($this->context->tenant(), $this->validated($request, false), $patient, $this->canSeeHealth($request));

        return ApiResponse::success($this->detail($request, $patient));
    }

    /** "Abrir prontuário" a partir do agendamento. */
    public function fromAppointment(string $appointmentId): JsonResponse
    {
        $patient = $this->clinic->patientForAppointment($this->context->tenant(), Appointment::query()->findOrFail($appointmentId));

        return ApiResponse::success(['patient_id' => $patient->id]);
    }

    public function records(string $id): JsonResponse
    {
        $patient = Patient::query()->findOrFail($id);
        $this->clinic->logAccess($patient, 'prontuário');
        $records = ClinicalRecord::query()->where('patient_id', $patient->id)->orderByDesc('created_at')->get();

        return ApiResponse::success($records->map(fn (ClinicalRecord $r) => self::record($r))->all());
    }

    public function storeRecord(Request $request, string $id): JsonResponse
    {
        $patient = Patient::query()->findOrFail($id);
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(ClinicalRecord::KINDS))], 'body' => ['required', 'array'], 'body.text' => ['nullable', 'string', 'max:20000'],
            'body.items' => ['nullable', 'array', 'max:30'], 'body.days' => ['nullable', 'integer', 'between:0,365'], 'body.cid' => ['nullable', 'string', 'max:10'],
            'appointment_id' => ['nullable', 'uuid'], 'amends_id' => ['nullable', 'uuid'],
        ]);

        return ApiResponse::success(self::record($this->clinic->addRecord($this->context->tenant(), $patient, $request->user(), $data)), 201);
    }

    /** Registro para impressão (receita, atestado, pedido de exames): cabeçalho da empresa/filial e o paciente. */
    public function printable(Request $request, string $recordId): JsonResponse
    {
        $record = ClinicalRecord::query()->findOrFail($recordId);
        $patient = Patient::query()->with('person')->findOrFail($record->patient_id);
        $this->clinic->logAccess($patient, 'impressão', $record->id);
        $tenant = $this->context->tenant();
        $branchId = $record->appointment_id ? Appointment::query()->whereKey($record->appointment_id)->value('branch_id') : null;
        $branch = $branchId ? Branch::query()->find($branchId) : Branch::query()->orderByDesc('is_headquarters')->first();

        return ApiResponse::success(self::record($record) + [
            'company' => ['name' => $tenant->trade_name ?: $tenant->legal_name, 'document' => $branch?->cnpj ?? $tenant->tax_id,
                'address' => $branch?->address, 'branch' => $branch?->name],
            'patient' => ['name' => $patient->social_name ?: $patient->person->name, 'document' => $patient->person->document,
                'birth_date' => $patient->birth_date?->toDateString()],
        ]);
    }

    private function canSeeHealth(Request $request): bool
    {
        return (bool) $request->user()?->hasPermission('clinic.records');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $creating): array
    {
        return $request->validate([
            'person_id' => ['nullable', 'uuid'], 'name' => [$creating ? 'required_without:person_id' : 'sometimes', 'nullable', 'string', 'min:2', 'max:200'],
            'document' => ['nullable', 'string', 'max:18'], 'phone' => ['nullable', 'string', 'max:20'], 'email' => ['nullable', 'email', 'max:160'],
            'birth_date' => ['nullable', 'date', 'before_or_equal:today'], 'sex' => ['nullable', Rule::in(['female', 'male', 'other'])],
            'social_name' => ['nullable', 'string', 'max:120'], 'blood_type' => ['nullable', Rule::in(['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'])],
            'allergies' => ['nullable', 'string', 'max:2000'], 'conditions' => ['nullable', 'string', 'max:2000'], 'medications' => ['nullable', 'string', 'max:2000'],
            'emergency_contact' => ['nullable', 'array'], 'emergency_contact.name' => ['nullable', 'string', 'max:120'], 'emergency_contact.phone' => ['nullable', 'string', 'max:20'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);
    }

    /** @return array<string, mixed> */
    private function summary(Patient $p): array
    {
        return ['id' => $p->id, 'person_id' => $p->person_id, 'name' => $p->person->name, 'social_name' => $p->social_name, 'document' => $p->person->document,
            'phone' => $p->person->phone, 'email' => $p->person->email, 'birth_date' => $p->birth_date?->toDateString(), 'sex' => $p->sex];
    }

    /** @return array<string, mixed> */
    private function detail(Request $request, Patient $p): array
    {
        $health = $this->canSeeHealth($request);
        if ($health) {
            $this->clinic->logAccess($p, 'ficha');
        }
        $appointments = Appointment::query()->with('product')->where('customer_id', $p->person_id)->orderByDesc('starts_at')->limit(20)->get();

        return $this->summary($p) + ['health' => $health ? $p->only(Patient::HEALTH) : null,
            'appointments' => $appointments->map(fn (Appointment $a) => AgendaController::present($a))->all()];
    }

    /** @return array<string, mixed> */
    public static function record(ClinicalRecord $r): array
    {
        return $r->only(['id', 'patient_id', 'professional_id', 'appointment_id', 'amends_id', 'kind', 'body', 'signature', 'author_id'])
            + ['kind_label' => ClinicalRecord::KINDS[$r->kind] ?? $r->kind, 'created_at' => $r->created_at->toIso8601String()];
    }
}
