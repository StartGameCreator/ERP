<?php

namespace App\Modules\Fiscal\Services;

use App\Modules\Fiscal\Models\FiscalDocument;
use App\Modules\Trade\Models\SalesOrder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Gera a NF-e/NFC-e de um pedido faturado: reserva o número, monta o XML, assina com o A1 da filial e valida
 * no schema oficial (XSD). Tudo numa transação: se algo falha, o número volta e nada fica pela metade.
 * A nota sai "assinada" (pronta para a SEFAZ); o envio e a autorização são feitos pelo SefazGateway (fila).
 */
class DocumentIssuer
{
    public function __construct(private EmitterService $emitters, private NFeBuilder $builder) {}

    public function fromSalesOrder(SalesOrder $order, int $model): FiscalDocument
    {
        if ($order->type !== 'order' || $order->status !== 'invoiced' || $order->taxes_frozen_at === null) {
            throw ValidationException::withMessages(['sales_order_id' => 'A nota é emitida a partir de um pedido faturado com o módulo fiscal.']);
        }
        $existing = FiscalDocument::query()->where('source_type', 'sales_order')->where('source_id', $order->id)
            ->whereNotIn('status', ['rejected', 'denied'])->first();
        if ($existing !== null) {
            throw ValidationException::withMessages(['sales_order_id' => "Este pedido já tem a nota {$existing->number} (".FiscalDocument::STATUSES[$existing->status].').']);
        }
        if ($model === 65 && (int) ($order->customer->ie_indicator ?? 9) === 1) {
            throw ValidationException::withMessages(['model' => 'NFC-e é só para consumidor final: para contribuinte do ICMS, emita NF-e.']);
        }

        $order->loadMissing('branch');
        $emitter = $this->emitters->for($order->branch);
        if ($model === 65 && ($emitter->csc_id === null || $emitter->getRawOriginal('csc_token') === null)) {
            throw ValidationException::withMessages(['model' => 'Cadastre o CSC (código de segurança do contribuinte) da filial para emitir NFC-e.']);
        }
        $tools = $this->emitters->tools($emitter, $model);

        return DB::transaction(function () use ($order, $emitter, $tools, $model) {
            $numbering = $this->emitters->nextNumber($emitter, $model);
            $issuedAt = now();
            $built = $this->builder->fromSalesOrder($order, $emitter, $model, $numbering['series'], $numbering['number'], $issuedAt);
            try {
                $signed = $tools->signNFe($built['xml']); // assina, inclui o QR Code (NFC-e) e valida no XSD
            } catch (Throwable $e) {
                throw ValidationException::withMessages(['xml' => 'XML recusado na validação do schema: '.self::cleanMessage($e->getMessage())]);
            }

            return FiscalDocument::create([
                'tenant_id' => $order->tenant_id, 'branch_id' => $order->branch_id, 'model' => $model,
                'series' => $numbering['series'], 'number' => $numbering['number'], 'access_key' => $built['key'],
                'environment' => $emitter->environment, 'emission_type' => $emitter->contingency_type ?? 1,
                'status' => 'signed', 'source_type' => 'sales_order', 'source_id' => $order->id, 'operation_id' => $order->fiscal_operation_id,
                'recipient_name' => $order->customer->name, 'recipient_document' => $order->customer->document,
                'total_cents' => $built['total_cents'], 'issued_at' => $issuedAt, 'xml' => $signed, 'user_id' => Auth::id(),
            ]);
        });
    }

    private static function cleanMessage(string $message): string
    {
        return mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags($message))), 0, 1000);
    }
}
