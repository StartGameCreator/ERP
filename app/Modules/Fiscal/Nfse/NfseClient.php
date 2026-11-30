<?php

namespace App\Modules\Fiscal\Nfse;

use App\Modules\Fiscal\Models\FiscalEmitter;

/**
 * API do Sistema Nacional da NFS-e (Sefin Nacional / Ambiente de Dados Nacional), com TLS mútuo pelo A1 da filial.
 * Devolve o corpo da resposta como veio (JSON) e o código HTTP. Sem resposta (rede, tempo, TLS): NfseUnavailable.
 * Nos testes a implementação é a tests/Support/FakeNfse.
 */
interface NfseClient
{
    /** Envia a DPS assinada; 201 = NFS-e gerada. @return array{status: int, body: string} */
    public function send(FiscalEmitter $emitter, string $signedDps): array;

    /** @return array{status: int, body: string} */
    public function consult(FiscalEmitter $emitter, string $accessKey): array;

    /** Pedido de registro de evento (cancelamento) assinado. @return array{status: int, body: string} */
    public function event(FiscalEmitter $emitter, string $accessKey, string $signedEvent): array;

    /** DANFSe (PDF) gerado pelo Ambiente Nacional. */
    public function danfse(FiscalEmitter $emitter, string $accessKey): string;
}
