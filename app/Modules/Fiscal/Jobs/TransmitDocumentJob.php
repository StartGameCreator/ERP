<?php

namespace App\Modules\Fiscal\Jobs;

use App\Modules\Fiscal\Models\FiscalDocument;
use App\Modules\Fiscal\Nfse\NfseIssuer;
use App\Modules\Fiscal\Services\DocumentTransmitter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Envia a nota à SEFAZ (ou consulta o recibo, se já foi enviada). Uma tentativa por mensagem: as novas tentativas são
 * agendadas na própria nota (next_attempt_at) e disparadas pelo erp:fiscal:transmit, então a nota nunca se perde.
 */
class TransmitDocumentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public string $documentId)
    {
        $this->onQueue('fiscal');
    }

    public function handle(DocumentTransmitter $transmitter, NfseIssuer $nfse): void
    {
        $doc = FiscalDocument::withoutGlobalScopes()->find($this->documentId);
        if ($doc !== null) {
            $doc->model === NfseIssuer::MODEL ? $nfse->transmit($doc) : $transmitter->transmit($doc);
        }
    }
}
