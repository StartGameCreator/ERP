<?php

namespace App\Modules\Clinic\Services;

use App\Modules\Agenda\Models\Appointment;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Clinic\Models\Claim;
use App\Modules\Clinic\Models\ClaimBatch;
use App\Modules\Clinic\Models\Insurer;
use App\Modules\Clinic\Models\InsurerPrice;
use App\Modules\Clinic\Models\Patient;
use App\Modules\Clinic\Models\PatientCard;
use App\Modules\Finance\Models\Title;
use App\Modules\Finance\Services\TitleService;
use App\Modules\Trade\Support\DocumentNumbers;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Convênios: valor do atendimento pela operadora, guias (uma por atendimento), lotes que viram título a receber
 * da operadora e o retorno do lote (pago, glosado ou em parte).
 */
class InsuranceService
{
    public function __construct(private TitleService $titles) {}

    /**
     * Termos do atendimento por convênio: a carteirinha precisa ser do cliente do agendamento, ativa e válida na data,
     * e a operadora precisa ter preço para o procedimento.
     *
     * @return array{card_id: string, insurer_price_cents: int, price_cents: int}
     */
    public function appointmentTerms(string $cardId, ?string $customerId, string $productId, Carbon $date): array
    {
        $card = PatientCard::query()->with('plan.insurer')->where('active', true)->find($cardId)
            ?? throw ValidationException::withMessages(['card_id' => 'Carteirinha não encontrada ou inativa.']);
        $patient = Patient::query()->find($card->patient_id);
        if ($customerId === null || $patient?->person_id !== $customerId) {
            throw ValidationException::withMessages(['card_id' => 'A carteirinha não é do cliente deste agendamento.']);
        }
        if ($card->valid_until !== null && $card->valid_until->lt($date->copy()->startOfDay())) {
            throw ValidationException::withMessages(['card_id' => 'Carteirinha vencida em '.$card->valid_until->format('d/m/Y').'.']);
        }
        if (! $card->plan->active || ! $card->plan->insurer->active) {
            throw ValidationException::withMessages(['card_id' => 'Plano ou operadora inativos.']);
        }
        $price = InsurerPrice::query()->where('insurer_id', $card->plan->insurer_id)->where('product_id', $productId)->first()
            ?? throw ValidationException::withMessages(['card_id' => "{$card->plan->insurer->name} não tem preço para este procedimento: cadastre na tabela do convênio."]);

        return ['card_id' => $card->id, 'insurer_price_cents' => $price->price_cents, 'price_cents' => $price->copay_cents];
    }

    /**
     * Guias dos atendimentos por convênio (chamado ao concluir o atendimento).
     *
     * @param  Collection<int, Appointment>  $appointments
     */
    public function claimsFor(Collection $appointments): void
    {
        foreach ($appointments->whereNotNull('card_id') as $a) {
            $card = PatientCard::query()->with('plan')->findOrFail($a->card_id);
            $price = InsurerPrice::query()->where('insurer_id', $card->plan->insurer_id)->where('product_id', $a->product_id)->first();
            Claim::query()->firstOrCreate(['appointment_id' => $a->id], [
                'tenant_id' => $a->tenant_id, 'insurer_id' => $card->plan->insurer_id, 'card_id' => $card->id, 'product_id' => $a->product_id,
                'tuss_code' => $price?->tuss_code, 'authorization' => $a->authorization, 'service_date' => $a->starts_at->toDateString(),
                'amount_cents' => (int) $a->insurer_price_cents, 'status' => 'pending',
            ]);
        }
    }

    /** Conclui atendimentos só de convênio (sem nada a cobrar do paciente): ficam concluídos e geram a guia. */
    public function concludeWithoutPayment(Appointment $appointment): Claim
    {
        if ($appointment->card_id === null) {
            throw ValidationException::withMessages(['appointment' => 'Este atendimento é particular: feche pelo caixa.']);
        }
        if ($appointment->price_cents > 0) {
            throw ValidationException::withMessages(['appointment' => 'Há coparticipação a cobrar: feche pelo caixa.']);
        }
        if (! in_array($appointment->status, ['booked', 'confirmed', 'arrived', 'in_service'], true)) {
            throw ValidationException::withMessages(['appointment' => 'Este atendimento já foi concluído ou cancelado.']);
        }

        return DB::transaction(function () use ($appointment) {
            $appointment->forceFill(['status' => 'done'])->save();
            $this->claimsFor(collect([$appointment]));

            return Claim::query()->where('appointment_id', $appointment->id)->firstOrFail();
        });
    }

    /**
     * Fecha um lote com as guias a enviar da operadora (até a data) e lança o título a receber da operadora.
     */
    public function batch(Insurer $insurer, ?string $until): ClaimBatch
    {
        return DB::transaction(function () use ($insurer, $until) {
            $claims = Claim::query()->where('insurer_id', $insurer->id)->where('status', 'pending')
                ->when($until, fn ($q) => $q->where('service_date', '<=', $until))->lockForUpdate()->get();
            if ($claims->isEmpty()) {
                throw ValidationException::withMessages(['insurer_id' => "Não há guias a enviar para {$insurer->name}."]);
            }
            $total = (int) $claims->sum('amount_cents');
            $number = DocumentNumbers::next($insurer->tenant_id, 'clinic_batch');
            $batch = ClaimBatch::create(['tenant_id' => $insurer->tenant_id, 'insurer_id' => $insurer->id, 'number' => $number, 'status' => 'sent',
                'total_cents' => $total, 'user_id' => Auth::id(), 'sent_at' => now()]);
            $title = $this->titles->create([
                'tenant_id' => $insurer->tenant_id, 'kind' => 'receivable', 'person_id' => $insurer->person_id, 'description' => "Lote {$number} — {$insurer->name}",
                'document_type' => 'clinic_batch', 'document_id' => $batch->id, 'installment' => 1, 'installments' => 1,
                'due_date' => now()->addDays($insurer->payment_days)->toDateString(), 'amount_cents' => $total,
            ]);
            $batch->forceFill(['title_id' => $title->id])->save();
            Claim::query()->whereIn('id', $claims->pluck('id'))->update(['status' => 'batched', 'batch_id' => $batch->id, 'updated_at' => now()]);

            return $batch;
        });
    }

    /**
     * Retorno do lote: quanto a operadora pagou de cada guia (o resto é glosa). Ajusta o título ao valor reconhecido
     * enquanto ele ainda não tiver recebimento; depois disso, a diferença fica para acerto no financeiro.
     *
     * @param  list<array{id: string, paid_cents: int, denial_reason?: ?string}>  $results
     */
    public function settle(ClaimBatch $batch, array $results): ClaimBatch
    {
        if ($batch->status !== 'sent') {
            throw ValidationException::withMessages(['batch' => 'O retorno deste lote já foi registrado.']);
        }

        return DB::transaction(function () use ($batch, $results) {
            $claims = Claim::query()->where('batch_id', $batch->id)->lockForUpdate()->get()->keyBy('id');
            $given = collect($results)->keyBy('id');
            if ($given->keys()->diff($claims->keys())->isNotEmpty()) {
                throw ValidationException::withMessages(['claims' => 'Há guia que não é deste lote.']);
            }
            foreach ($claims as $claim) {
                // Guia sem retorno informado = paga integralmente.
                $paid = min($claim->amount_cents, max(0, (int) ($given[$claim->id]['paid_cents'] ?? $claim->amount_cents)));
                $reason = $given[$claim->id]['denial_reason'] ?? null;
                if ($paid < $claim->amount_cents && trim((string) $reason) === '') {
                    throw ValidationException::withMessages(['claims' => 'Informe o motivo da glosa de cada guia paga a menos.']);
                }
                $claim->forceFill(['paid_cents' => $paid, 'denial_reason' => $paid < $claim->amount_cents ? mb_substr((string) $reason, 0, 255) : null,
                    'status' => $paid === $claim->amount_cents ? 'paid' : ($paid === 0 ? 'denied' : 'partial')])->save();
            }
            $paid = (int) $claims->sum('paid_cents');
            $batch->forceFill(['status' => 'settled', 'paid_cents' => $paid, 'denied_cents' => $batch->total_cents - $paid, 'settled_at' => now()])->save();

            $title = $batch->title_id ? Title::query()->find($batch->title_id) : null;
            if ($title !== null && $title->status === 'open' && (int) $title->paid_cents === 0 && $paid < $title->amount_cents) {
                if ($paid === 0) {
                    $this->titles->cancel($title);
                } else {
                    $title->forceFill(['amount_cents' => $paid, 'notes' => trim(($title->notes ? $title->notes."\n" : '').'Glosa de '.self::money($batch->denied_cents).' no retorno do lote.')])->save();
                }
            }
            AuditService::record('clinic_batch.settled', null, [], ['batch_id' => $batch->id, 'paid_cents' => $paid, 'denied_cents' => $batch->denied_cents]);

            return $batch;
        });
    }

    private static function money(int $cents): string
    {
        return 'R$ '.number_format($cents / 100, 2, ',', '.');
    }
}
