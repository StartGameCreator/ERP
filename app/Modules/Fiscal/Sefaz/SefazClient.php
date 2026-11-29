<?php

namespace App\Modules\Fiscal\Sefaz;

use App\Modules\Fiscal\Models\FiscalEmitter;

/**
 * Comunicação com a SEFAZ (webservices da NF-e/NFC-e). Cada chamada devolve o XML enviado e o recebido, sem
 * interpretar: quem interpreta é o SefazResponse. Falha de comunicação (sem resposta, tempo esgotado, certificado
 * recusado no TLS) lança SefazUnavailable.
 *
 * Nos testes a implementação é trocada por uma SEFAZ simulada (tests/Support/FakeSefaz).
 */
interface SefazClient
{
    /** Status do serviço (107 = em operação). $emissionType 6/7 consulta a SVC. @return array{request: string, response: string} */
    public function status(FiscalEmitter $emitter, int $model, int $emissionType = 1): array;

    /**
     * Envia uma nota assinada (lote de 1). Síncrono: o protocolo volta na resposta; assíncrono: volta o recibo.
     * $emissionType 6/7 envia para a SVC.
     *
     * @return array{request: string, response: string}
     */
    public function authorize(FiscalEmitter $emitter, int $model, string $signedXml, bool $synchronous, int $emissionType = 1): array;

    /** @return array{request: string, response: string} */
    public function receipt(FiscalEmitter $emitter, int $model, string $receipt, int $emissionType = 1): array;

    /** @return array{request: string, response: string} */
    public function consult(FiscalEmitter $emitter, int $model, string $accessKey): array;

    /** Evento de cancelamento. @return array{request: string, response: string, proc: ?string} */
    public function cancel(FiscalEmitter $emitter, int $model, string $accessKey, string $protocol, string $justification): array;

    /** Carta de correção (só NF-e). @return array{request: string, response: string, proc: ?string} */
    public function correction(FiscalEmitter $emitter, string $accessKey, string $text, int $sequence): array;

    /** Inutilização de uma faixa de números. @return array{request: string, response: string, proc: ?string} */
    public function void(FiscalEmitter $emitter, int $model, int $series, int $from, int $to, string $justification): array;

    /** EPEC no Ambiente Nacional para uma NF-e já montada com tpEmis 4. @return array{request: string, response: string, proc: ?string} */
    public function epec(FiscalEmitter $emitter, string $signedXml, string $reason): array;
}
