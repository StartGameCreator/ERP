<?php

namespace App\Modules\Clinic\Services;

use App\Models\User;
use App\Modules\Agenda\Models\Appointment;
use App\Modules\Agenda\Models\Professional;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Clinic\Models\ClinicalRecord;
use App\Modules\Clinic\Models\Patient;
use App\Modules\MasterData\Models\Person;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Pacientes (ficha ligada ao cadastro de pessoas) e prontuário imutável, com acesso registrado na auditoria. */
class ClinicService
{
    /**
     * Cria ou atualiza a ficha. Sem person_id, cria a pessoa (cliente) com nome, documento, telefone e e-mail.
     *
     * @param  array<string, mixed>  $data
     */
    public function savePatient(Tenant $tenant, array $data, ?Patient $patient = null, bool $withHealth = false): Patient
    {
        return DB::transaction(function () use ($tenant, $data, $patient, $withHealth) {
            $person = $patient?->person ?? (isset($data['person_id']) ? Person::query()->findOrFail($data['person_id']) : null);
            $contact = array_filter(array_intersect_key($data, array_flip(['name', 'document', 'phone', 'email'])), fn ($v) => $v !== null);
            if (isset($contact['document'])) {
                $contact['document'] = preg_replace('/\D/', '', $contact['document']);
                $dup = Person::query()->where('document', $contact['document'])->when($person, fn ($q) => $q->whereKeyNot($person->id))->first();
                if ($dup !== null) {
                    throw ValidationException::withMessages(['document' => "Este CPF já está no cadastro ({$dup->name}): busque o paciente pelo nome."]);
                }
            }
            if ($person === null) {
                if (trim((string) ($contact['name'] ?? '')) === '') {
                    throw ValidationException::withMessages(['name' => 'Informe o nome do paciente.']);
                }
                $person = Person::create($contact + ['tenant_id' => $tenant->id, 'kind' => 'individual', 'roles' => ['customer'], 'ie_indicator' => 9,
                    'final_consumer' => true, 'active' => true]);
            } elseif ($contact !== []) {
                $person->fill($contact)->save();
            }
            $patient ??= Patient::query()->firstOrNew(['person_id' => $person->id], ['tenant_id' => $tenant->id]);
            $fields = ['birth_date', 'sex', 'social_name'];
            if ($withHealth) {
                $fields = [...$fields, ...Patient::HEALTH];
            }
            $patient->fill(array_intersect_key($data, array_flip($fields)))->save();

            return $patient->load('person');
        });
    }

    /** Paciente do agendamento: a pessoa vinculada, ou cria a pessoa com o nome/telefone e vincula ao agendamento. */
    public function patientForAppointment(Tenant $tenant, Appointment $appointment): Patient
    {
        return DB::transaction(function () use ($tenant, $appointment) {
            if ($appointment->customer_id === null) {
                $person = Person::create(['tenant_id' => $tenant->id, 'kind' => 'individual', 'name' => $appointment->customer_name, 'phone' => $appointment->customer_phone,
                    'email' => $appointment->customer_email, 'roles' => ['customer'], 'ie_indicator' => 9, 'final_consumer' => true, 'active' => true]);
                $appointment->forceFill(['customer_id' => $person->id])->save();
            }

            return Patient::query()->firstOrCreate(['person_id' => $appointment->customer_id], ['tenant_id' => $tenant->id])->load('person');
        });
    }

    /**
     * Novo registro, assinado por quem registra (com o conselho do profissional ligado ao usuário, se houver).
     *
     * @param  array{kind: string, body: array<string, mixed>, appointment_id?: ?string, amends_id?: ?string}  $data
     */
    public function addRecord(Tenant $tenant, Patient $patient, User $author, array $data): ClinicalRecord
    {
        $body = $this->body($data['kind'], $data['body'] ?? []);
        $amends = null;
        if ($data['kind'] === 'addendum') {
            $amends = ClinicalRecord::query()->where('patient_id', $patient->id)->whereNull('amends_id')->find($data['amends_id'] ?? null)
                ?? throw ValidationException::withMessages(['amends_id' => 'Escolha o registro deste paciente que o adendo complementa.']);
        }
        $appointment = isset($data['appointment_id']) ? Appointment::query()->find($data['appointment_id']) : null;
        $professional = Professional::query()->where('user_id', $author->id)->where('active', true)->orderByDesc('updated_at')->first()
            ?? ($appointment ? Professional::query()->find($appointment->professional_id) : null);
        if ($professional !== null && $professional->user_id !== null && $professional->user_id !== $author->id) {
            $professional = null; // assina quem registra: não usa o conselho de outro profissional
        }

        $record = ClinicalRecord::create([
            'tenant_id' => $tenant->id, 'patient_id' => $patient->id, 'professional_id' => $professional?->id, 'appointment_id' => $appointment?->id,
            'amends_id' => $amends?->id, 'kind' => $data['kind'], 'body' => $body, 'author_id' => $author->id, 'created_at' => now(),
            'signature' => ['name' => $professional?->name ?? $author->name, 'council' => $professional?->council
                ? trim("{$professional->council} {$professional->council_number}".($professional->council_uf ? "/{$professional->council_uf}" : '')) : null,
                'specialty' => $professional?->specialty],
        ]);
        AuditService::record('clinic_record.created', null, [], ['record_id' => $record->id, 'patient_id' => $patient->id, 'kind' => $record->kind]);

        return $record;
    }

    /** Acesso ao prontuário fica na auditoria (LGPD: dado sensível de saúde). */
    public function logAccess(Patient $patient, string $what, ?string $recordId = null): void
    {
        AuditService::record('clinic_record.viewed', null, [], array_filter(['patient_id' => $patient->id, 'what' => $what, 'record_id' => $recordId]));
    }

    /** @param  array<string, mixed>  $body @return array<string, mixed> */
    private function body(string $kind, array $body): array
    {
        $text = trim((string) ($body['text'] ?? ''));
        $items = array_values(array_filter($body['items'] ?? [], fn ($i) => is_array($i) ? trim((string) ($i['medication'] ?? '')) !== '' : trim((string) $i) !== ''));
        $clean = match ($kind) {
            'prescription' => ['items' => array_map(fn ($i) => ['medication' => mb_substr(trim((string) $i['medication']), 0, 200),
                'dosage' => mb_substr(trim((string) ($i['dosage'] ?? '')), 0, 120), 'instructions' => mb_substr(trim((string) ($i['instructions'] ?? '')), 0, 500)], $items), 'text' => $text],
            'exam_request' => ['items' => array_map(fn ($i) => mb_substr(trim((string) $i), 0, 200), $items), 'text' => $text],
            'certificate' => ['days' => max(0, (int) ($body['days'] ?? 0)), 'cid' => mb_substr(trim((string) ($body['cid'] ?? '')), 0, 10) ?: null, 'text' => $text],
            default => ['text' => $text],
        };
        $empty = match ($kind) {
            'prescription', 'exam_request' => $clean['items'] === [],
            'certificate' => $clean['days'] === 0 && $text === '',
            default => $text === '',
        };
        if ($empty) {
            throw ValidationException::withMessages(['body' => match ($kind) {
                'prescription' => 'Inclua ao menos um medicamento.', 'exam_request' => 'Inclua ao menos um exame.',
                'certificate' => 'Informe os dias de afastamento ou o texto do atestado.', default => 'Escreva o registro.',
            }]);
        }

        return $clean;
    }
}
