<?php

namespace App\Modules\Agenda\Services;

use App\Modules\Agenda\Models\Appointment;
use App\Modules\Clinic\Services\InsuranceService;
use App\Modules\Fiscal\Nfse\NfseIssuer;
use App\Modules\Pos\Services\PosService;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Atendimento concluído: um ou mais agendamentos do mesmo cliente viram uma venda do PDV (financeiro e caixa),
 * com NFS-e opcional (serviço não vai em NFC-e).
 */
class AgendaCheckout
{
    public function __construct(private PosService $pos, private NfseIssuer $nfse, private InsuranceService $insurance) {}

    /**
     * @param  list<string>  $appointmentIds
     * @param  array{cash_session_id?: ?string, payments: list<array{payment_method_id: string, amount_cents: int, charge_id?: ?string}>,
     *               customer_document?: ?string, customer_name?: ?string, document?: ?string, discount_cents?: ?int}  $data
     * @return array{order: mixed, change_cents: int, documents: list<mixed>, document_error: ?string}
     */
    public function close(Tenant $tenant, array $appointmentIds, array $data): array
    {
        $result = DB::transaction(function () use ($tenant, $appointmentIds, $data) {
            $appointments = Appointment::query()->with('product')->whereIn('id', $appointmentIds)->lockForUpdate()->get();
            if ($appointments->count() !== count(array_unique($appointmentIds))) {
                throw ValidationException::withMessages(['appointment_ids' => 'Agendamento não encontrado.']);
            }
            if ($appointments->pluck('branch_id')->unique()->count() > 1) {
                throw ValidationException::withMessages(['appointment_ids' => 'Feche juntos só atendimentos da mesma filial.']);
            }
            foreach ($appointments as $a) {
                if (! in_array($a->status, ['booked', 'confirmed', 'arrived', 'in_service', 'ready'], true) || $a->sales_order_id !== null) {
                    throw ValidationException::withMessages(['appointment_ids' => "O atendimento de {$a->customer_name} ({$a->product->name}) já foi fechado ou cancelado."]);
                }
            }
            $first = $appointments->first();
            $result = $this->pos->sell($tenant, [
                'branch_id' => $first->branch_id, 'cash_session_id' => $data['cash_session_id'] ?? null, 'document' => 'none',
                'customer_id' => empty($data['customer_document']) ? $first->customer_id : null,
                'customer_document' => $data['customer_document'] ?? null, 'customer_name' => $data['customer_name'] ?? $first->customer_name,
                'discount_cents' => $data['discount_cents'] ?? 0, 'payments' => $data['payments'],
                'items' => $appointments->map(fn (Appointment $a) => ['product_id' => $a->product_id, 'quantity' => '1', 'unit_price_cents' => $a->price_cents, 'discount_cents' => 0])->values()->all(),
            ]);
            Appointment::query()->whereIn('id', $appointments->pluck('id'))->update(['status' => 'done', 'sales_order_id' => $result['order']->id, 'updated_at' => now()]);
            // Atendimentos por convênio: a coparticipação foi cobrada aqui; a operadora paga pela guia (Clínicas 13B).
            $this->insurance->claimsFor($appointments);

            return $result;
        });

        [$documents, $error] = [[], null];
        if (($data['document'] ?? 'none') === 'nfse' && in_array('fiscal', $tenant->modules ?? [], true)) {
            try {
                $documents = $this->nfse->fromSalesOrder($result['order']->fresh(['customer', 'branch']));
            } catch (ValidationException $e) {
                $error = collect($e->errors())->flatten()->implode(' ');
            } catch (Throwable $e) {
                report($e);
                $error = 'Não foi possível emitir a NFS-e agora: emita pelo Fiscal a partir da venda.';
            }
        }

        return ['order' => $result['order'], 'change_cents' => $result['change_cents'], 'documents' => $documents, 'document_error' => $error];
    }
}
