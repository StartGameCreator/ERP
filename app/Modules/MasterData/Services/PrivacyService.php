<?php

namespace App\Modules\MasterData\Services;

use App\Models\User;
use App\Modules\Agenda\Models\Appointment;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Clinic\Models\ClinicalRecord;
use App\Modules\Clinic\Models\Patient;
use App\Modules\Finance\Models\Title;
use App\Modules\Fiscal\Models\FiscalDocument;
use App\Modules\MasterData\Models\Person;
use App\Modules\Pet\Models\Pet;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Trade\Models\SalesOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Direitos do titular (LGPD art. 18): relatório dos dados tratados e anonimização.
 * O que a lei manda guardar fica: documentos fiscais (5 anos, CTN art. 173) e prontuário (20 anos, CFM 1.821/2007).
 */
class PrivacyService
{
    /** @return array<string, mixed> */
    public function export(Person $person, User $by): array
    {
        $patient = class_exists(Patient::class) ? Patient::query()->where('person_id', $person->id)->first() : null;
        $withHealth = $patient !== null && $by->hasPermission('clinic.records');
        $report = [
            'gerado_em' => now()->toIso8601String(),
            'titular' => $person->only(['name', 'trade_name', 'kind', 'document', 'state_registration', 'email', 'phone', 'zip', 'street', 'number', 'complement', 'district', 'city', 'state', 'notes', 'created_at']),
            'vendas' => SalesOrder::query()->where('customer_id', $person->id)->orderBy('issue_date')->get()
                ->map(fn ($o) => ['numero' => $o->number, 'tipo' => $o->type, 'data' => $o->issue_date?->toDateString(), 'total_centavos' => $o->total_cents, 'situacao' => $o->status])->all(),
            'titulos' => Title::query()->where('person_id', $person->id)->orderBy('due_date')->get()
                ->map(fn ($t) => ['numero' => $t->number, 'tipo' => $t->kind, 'vencimento' => $t->due_date?->toDateString(), 'valor_centavos' => $t->amount_cents, 'situacao' => $t->status])->all(),
            'documentos_fiscais' => FiscalDocument::query()->where('recipient_document', $person->document ?: '__none__')->orderBy('issued_at')->get()
                ->map(fn ($d) => ['modelo' => $d->model, 'numero' => $d->number, 'emissao' => $d->issued_at?->toIso8601String(), 'total_centavos' => $d->total_cents])->all(),
            'agendamentos' => Appointment::query()->with('product')->where('customer_id', $person->id)->orderBy('starts_at')->get()
                ->map(fn ($a) => ['inicio' => $a->starts_at->toIso8601String(), 'servico' => $a->product?->name, 'situacao' => $a->status])->all(),
            'pets' => Pet::query()->where('tutor_id', $person->id)->get()->map(fn ($p) => $p->only(['name', 'species', 'breed', 'birth_date']))->all(),
            'paciente' => $patient === null ? null : ($withHealth
                ? ['ficha' => $patient->only(['birth_date', 'sex', 'social_name', ...Patient::HEALTH]), 'registros_no_prontuario' => ClinicalRecord::query()->where('patient_id', $patient->id)->count(),
                    'observacao' => 'O conteúdo do prontuário é entregue ao paciente pelo profissional responsável, mediante solicitação.']
                : ['observacao' => 'Há ficha de paciente; dados de saúde só podem ser exportados por profissional com acesso ao prontuário.']),
        ];
        AuditService::record('privacy.exported', $person, [], [], ['person_id' => $person->id]);

        return $report;
    }

    /**
     * Anonimiza o titular (pessoa física): apaga contato, documento e endereço e o nome nos agendamentos. Vendas,
     * títulos e notas continuam (obrigação legal), ligados ao registro anonimizado.
     */
    public function anonymize(Person $person, string $reason): Person
    {
        if ($person->kind !== 'individual') {
            throw ValidationException::withMessages(['person' => 'A LGPD protege pessoas físicas: empresas não são anonimizadas.']);
        }
        if (Branch::query()->where('pos_customer_id', $person->id)->exists()) {
            throw ValidationException::withMessages(['person' => 'Este é o "consumidor final" do PDV: não é um titular.']);
        }
        $patient = Patient::query()->where('person_id', $person->id)->first();
        if ($patient !== null && ClinicalRecord::query()->where('patient_id', $patient->id)->exists()) {
            throw ValidationException::withMessages(['person' => 'Há prontuário deste paciente: a guarda é obrigatória por 20 anos (CFM 1.821/2007). Não é possível anonimizar.']);
        }

        return DB::transaction(function () use ($person, $reason, $patient) {
            $label = 'Titular anonimizado '.strtoupper(substr($person->id, 0, 8));
            // saveQuietly: a própria anonimização não grava os dados antigos na auditoria.
            $person->forceFill(['name' => $label, 'trade_name' => null, 'document' => null, 'state_registration' => null, 'municipal_registration' => null,
                'email' => null, 'phone' => null, 'zip' => null, 'street' => null, 'number' => null, 'complement' => null, 'district' => null,
                'city' => null, 'city_ibge' => null, 'notes' => null, 'active' => false])->saveQuietly();
            // O histórico da pessoa na auditoria perde os valores (dados pessoais); data, autor e evento ficam.
            DB::select("SELECT set_config('app.audit_redact_id', ?, true)", [$person->id]);
            DB::table('audit_logs')->where('auditable_id', $person->id)->update(['old_values' => '{"redacted": true}', 'new_values' => '{"redacted": true}']);
            Appointment::query()->where('customer_id', $person->id)->update(['customer_name' => $label, 'customer_phone' => null, 'customer_email' => null, 'notes' => null, 'updated_at' => now()]);
            $patient?->forceFill(['social_name' => null, 'birth_date' => null, 'allergies' => null, 'conditions' => null, 'medications' => null, 'emergency_contact' => null, 'notes' => null])->saveQuietly();
            // Só o motivo e o id vão para a auditoria (nenhum dado pessoal).
            AuditService::record('privacy.anonymized', null, [], [], ['person_id' => $person->id, 'reason' => mb_substr($reason, 0, 255)]);

            return $person;
        });
    }
}
