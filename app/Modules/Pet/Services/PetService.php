<?php

namespace App\Modules\Pet\Services;

use App\Models\User;
use App\Modules\Agenda\Models\Appointment;
use App\Modules\Agenda\Models\Professional;
use App\Modules\MasterData\Models\Person;
use App\Modules\Pet\Models\Pet;
use App\Modules\Pet\Models\PetRecord;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Pets e tutores, prontuário veterinário (só inclusão) e carteira de vacinação. */
class PetService
{
    /**
     * Cadastra ou atualiza o pet. Sem tutor_id, cria o tutor (cliente) com nome, telefone e e-mail.
     *
     * @param  array<string, mixed>  $data
     */
    public function save(Tenant $tenant, array $data, ?Pet $pet = null): Pet
    {
        return DB::transaction(function () use ($tenant, $data, $pet) {
            $tutorId = $pet?->tutor_id ?? $data['tutor_id'] ?? null;
            if ($tutorId === null) {
                $tutor = $data['tutor'] ?? [];
                if (trim((string) ($tutor['name'] ?? '')) === '') {
                    throw ValidationException::withMessages(['tutor_id' => 'Escolha o tutor ou informe o nome dele.']);
                }
                $tutorId = Person::create(['tenant_id' => $tenant->id, 'kind' => 'individual', 'name' => trim($tutor['name']), 'phone' => $tutor['phone'] ?? null,
                    'email' => $tutor['email'] ?? null, 'roles' => ['customer'], 'ie_indicator' => 9, 'final_consumer' => true, 'active' => true])->id;
            } elseif ($pet === null) {
                Person::query()->findOrFail($tutorId);
            }
            $fields = array_intersect_key($data, array_flip(['name', 'species', 'breed', 'sex', 'birth_date', 'neutered', 'color', 'size', 'microchip', 'weight_kg', 'allergies', 'notes', 'deceased_on']));
            $pet ??= new Pet(['tenant_id' => $tenant->id, 'tutor_id' => $tutorId]);
            $pet->fill($fields)->save();

            return $pet->load('tutor');
        });
    }

    /**
     * Novo registro, assinado por quem registra (com o CRMV do profissional ligado ao usuário, se houver).
     *
     * @param  array{kind: string, performed_on?: ?string, body: array<string, mixed>, next_due_on?: ?string, appointment_id?: ?string}  $data
     */
    public function addRecord(Tenant $tenant, Pet $pet, User $author, array $data): PetRecord
    {
        $kind = $data['kind'];
        if (in_array($kind, PetRecord::CLINICAL, true) && ! $author->hasPermission('pet.records')) {
            throw ValidationException::withMessages(['kind' => 'Registro clínico (consulta, vacina, receita…) é só para o veterinário.']);
        }
        $body = $data['body'];
        $text = trim((string) ($body['text'] ?? ''));
        $clean = ['text' => $text];
        if (in_array($kind, ['vaccine', 'deworming'], true)) {
            $product = trim((string) ($body['product'] ?? ''));
            if ($product === '') {
                throw ValidationException::withMessages(['body' => $kind === 'vaccine' ? 'Informe a vacina aplicada.' : 'Informe o vermífugo.']);
            }
            $clean += ['product' => mb_substr($product, 0, 120), 'batch' => mb_substr(trim((string) ($body['batch'] ?? '')), 0, 40) ?: null];
        } elseif ($kind === 'prescription') {
            $items = array_values(array_filter($body['items'] ?? [], fn ($i) => is_array($i) && trim((string) ($i['medication'] ?? '')) !== ''));
            if ($items === []) {
                throw ValidationException::withMessages(['body' => 'Inclua ao menos um medicamento.']);
            }
            $clean['items'] = array_map(fn ($i) => ['medication' => mb_substr(trim((string) $i['medication']), 0, 200), 'dosage' => mb_substr(trim((string) ($i['dosage'] ?? '')), 0, 120),
                'instructions' => mb_substr(trim((string) ($i['instructions'] ?? '')), 0, 500)], $items);
        } elseif ($text === '') {
            throw ValidationException::withMessages(['body' => 'Escreva o registro.']);
        }
        if (isset($body['weight_kg']) && is_numeric($body['weight_kg']) && $body['weight_kg'] > 0) {
            $clean['weight_kg'] = round((float) $body['weight_kg'], 2);
        }
        $performed = Carbon::parse($data['performed_on'] ?? now()->toDateString());
        $next = isset($data['next_due_on']) ? Carbon::parse($data['next_due_on']) : null;
        if ($next !== null && $next->lte($performed)) {
            throw ValidationException::withMessages(['next_due_on' => 'A próxima dose precisa ser depois da aplicação.']);
        }
        $professional = Professional::query()->where('user_id', $author->id)->where('active', true)->orderByDesc('updated_at')->first();
        $appointment = isset($data['appointment_id']) ? Appointment::query()->where('pet_id', $pet->id)->find($data['appointment_id']) : null;

        return DB::transaction(function () use ($tenant, $pet, $author, $kind, $clean, $performed, $next, $professional, $appointment) {
            if (isset($clean['weight_kg'])) {
                $pet->forceFill(['weight_kg' => $clean['weight_kg']])->save();
            }

            return PetRecord::create([
                'tenant_id' => $tenant->id, 'pet_id' => $pet->id, 'professional_id' => $professional?->id, 'appointment_id' => $appointment?->id, 'kind' => $kind,
                'performed_on' => $performed->toDateString(), 'body' => $clean, 'next_due_on' => in_array($kind, ['vaccine', 'deworming'], true) ? $next?->toDateString() : null,
                'author_id' => $author->id, 'created_at' => now(),
                'signature' => ['name' => $professional?->name ?? $author->name, 'council' => $professional?->council
                    ? trim("{$professional->council} {$professional->council_number}".($professional->council_uf ? "/{$professional->council_uf}" : '')) : null],
            ]);
        });
    }
}
