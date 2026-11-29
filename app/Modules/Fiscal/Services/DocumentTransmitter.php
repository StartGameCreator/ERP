<?php

namespace App\Modules\Fiscal\Services;

use App\Modules\Fiscal\Jobs\TransmitDocumentJob;
use App\Modules\Fiscal\Models\FiscalDocument;
use App\Modules\Fiscal\Models\FiscalDocumentEvent;
use App\Modules\Fiscal\Models\FiscalEmitter;
use App\Modules\Fiscal\Sefaz\SefazClient;
use App\Modules\Fiscal\Sefaz\SefazResponse;
use App\Modules\Fiscal\Sefaz\SefazUnavailable;
use App\Modules\Trade\Models\SalesOrder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NFePHP\NFe\Complements;
use Throwable;

/**
 * Envio das notas à SEFAZ e leitura do retorno (Fase 9.4B). Nunca lança por causa da SEFAZ: o resultado fica na nota.
 *
 * - NFC-e: envio síncrono, na hora da venda. Se a SEFAZ não responde, a nota é refeita em contingência off-line
 *   (tpEmis 9, mesmo número, outra chave), sai impressa e é enviada depois.
 * - NF-e: envio assíncrono pela fila (recibo → consulta do recibo).
 * - EPEC (tpEmis 4): registra o evento no Ambiente Nacional; a nota fica em contingência e é autorizada depois.
 * - Sem resposta: tenta de novo em 1, 5, 15, 30 e 60 minutos (agendador). Duplicidade (204/539): consulta a chave
 *   e adota o que a SEFAZ tem. Rejeitada: o número volta como faixa a inutilizar.
 */
class DocumentTransmitter
{
    /** Espera entre tentativas, em minutos. */
    public const RETRY_MINUTES = [1, 5, 15, 30, 60];

    /** Serviço paralisado: tratado como falta de comunicação. */
    private const UNAVAILABLE_CODES = ['108', '109'];

    public function __construct(private SefazClient $sefaz, private EmitterService $emitters, private NFeBuilder $builder) {}

    public function transmit(FiscalDocument $doc): FiscalDocument
    {
        if ($doc->status === 'processing') {
            return $this->checkReceipt($doc);
        }
        if (! in_array($doc->status, ['signed', 'contingency'], true)) {
            return $doc;
        }
        $emitter = $this->emitterOf($doc);
        if ($doc->emission_type === 4 && $doc->status === 'signed') {
            return $this->registerEpec($doc, $emitter);
        }
        try {
            $result = $this->sefaz->authorize($emitter, $doc->model, $doc->xml, $doc->model === 65, $doc->emission_type);
            $response = new SefazResponse($result['response']);
        } catch (SefazUnavailable $e) {
            return $this->unavailable($doc, $emitter, $e->getMessage());
        }
        $this->log($doc, 'authorize', $result, $response->code(), $response->message());
        if (in_array($response->code(), self::UNAVAILABLE_CODES, true)) {
            return $this->unavailable($doc, $emitter, "[{$response->code()}] {$response->message()}");
        }
        $doc->attempts = (int) $doc->attempts + 1;
        if ($response->code() === '103') {
            $doc->forceFill(['status' => 'processing', 'receipt' => $response->receipt(), 'status_code' => 103, 'status_message' => $response->message(),
                'next_attempt_at' => now()->addMinute(), 'last_error' => null])->save();
            // Recibo: a SEFAZ processa o lote em segundos; consulta logo (o agendador cobre se a fila falhar).
            TransmitDocumentJob::dispatch($doc->id)->delay(now()->addSeconds(5));

            return $doc->fresh();
        }

        return $this->applyProtocol($doc, $response);
    }

    /** Consulta do recibo da NF-e enviada em lote assíncrono. */
    public function checkReceipt(FiscalDocument $doc): FiscalDocument
    {
        $emitter = $this->emitterOf($doc);
        try {
            $result = $this->sefaz->receipt($emitter, $doc->model, (string) $doc->receipt, $doc->emission_type === 4 ? 1 : $doc->emission_type);
            $response = new SefazResponse($result['response']);
        } catch (SefazUnavailable $e) {
            $doc->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 1000), 'next_attempt_at' => now()->addMinutes(self::delay((int) $doc->attempts))])->save();

            return $doc;
        }
        if ($response->code() === '105') { // lote em processamento
            $doc->forceFill(['next_attempt_at' => now()->addMinute()])->save();

            return $doc;
        }
        $this->log($doc, 'receipt', $result, $response->code(), $response->message());

        return $this->applyProtocol($doc, $response);
    }

    /** Consulta a situação da nota na SEFAZ pela chave e atualiza (útil depois de falha ou duplicidade). */
    public function consult(FiscalDocument $doc, ?string $key = null): FiscalDocument
    {
        $emitter = $this->emitterOf($doc);
        $key ??= $doc->access_key;
        try {
            $result = $this->sefaz->consult($emitter, $doc->model, $key);
            $response = new SefazResponse($result['response']);
        } catch (SefazUnavailable $e) {
            $doc->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 1000)])->save();

            return $doc;
        }
        $this->log($doc, 'consult', $result, $response->code(), $response->message(), ['access_key' => $key]);
        $protocol = $response->noteProtocol();
        if ($protocol === null || ! in_array($protocol['code'], [...SefazResponse::AUTHORIZED, ...SefazResponse::DENIED], true)) {
            return $doc; // a SEFAZ não tem esta chave (217) ou não há protocolo: nada muda
        }
        if ($key !== $doc->access_key) {
            // A nota original (antes da contingência off-line) chegou à SEFAZ: ela vale, a de contingência é descartada.
            $original = FiscalDocumentEvent::query()->where('document_id', $doc->id)->where('type', 'offline')->latest()->value('request_xml');
            $doc->forceFill(['access_key' => $key, 'xml' => $original, 'emission_type' => 1, 'previous_access_key' => null])->save();
        }

        return $this->applyProtocol($doc, $response);
    }

    private function applyProtocol(FiscalDocument $doc, SefazResponse $response): FiscalDocument
    {
        $protocol = $response->noteProtocol();
        $code = $protocol['code'] ?? $response->code();
        $message = $protocol['message'] ?? $response->message();
        $base = ['status_code' => (int) $code, 'status_message' => mb_substr($message, 0, 255), 'next_attempt_at' => null, 'last_error' => null];

        if ($protocol !== null && in_array($code, [...SefazResponse::AUTHORIZED, ...SefazResponse::DENIED], true)) {
            try {
                $proc = Complements::toAuthorize($doc->xml, $response->xml);
            } catch (Throwable $e) {
                // Protocolo de outra assinatura (ex.: a SEFAZ tem outra versão desta nota): confere pela chave.
                $doc->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 1000)])->save();

                return $this->consultOnce($doc);
            }
            $doc->forceFill($base + [
                'status' => in_array($code, SefazResponse::AUTHORIZED, true) ? 'authorized' : 'denied', 'authorized_xml' => $proc,
                'protocol' => $protocol['protocol'], 'authorized_at' => $protocol['received_at'] ? Carbon::parse($protocol['received_at']) : now(),
            ])->save();

            return $doc;
        }
        if (in_array($code, ['204', '539'], true)) {
            // Duplicidade: a SEFAZ já tem esta nota (204) ou outra chave com o mesmo número (539, contingência off-line).
            $doc->forceFill($base)->save();

            return $this->consult($doc, $code === '539' && $doc->previous_access_key ? $doc->previous_access_key : null);
        }

        $doc->forceFill($base + ['status' => 'rejected'])->save();
        if ($doc->emission_type === 1) {
            // Número não usado na SEFAZ: fica para inutilizar (a nota é refeita com outro número).
            DB::table('fiscal_number_gaps')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $doc->tenant_id, 'branch_id' => $doc->branch_id, 'model' => $doc->model,
                'series' => $doc->series, 'number_from' => $doc->number, 'number_to' => $doc->number, 'reason' => mb_substr("Nota rejeitada [{$code}] {$message}", 0, 255),
                'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        }

        return $doc;
    }

    /** Evita laço de consultas quando o protocolo não confere com o XML guardado. */
    private function consultOnce(FiscalDocument $doc): FiscalDocument
    {
        static $depth = 0;
        if ($depth > 0) {
            return $doc;
        }
        $depth++;
        try {
            return $this->consult($doc);
        } finally {
            $depth--;
        }
    }

    private function unavailable(FiscalDocument $doc, FiscalEmitter $emitter, string $error): FiscalDocument
    {
        $doc->forceFill(['attempts' => (int) $doc->attempts + 1, 'last_error' => mb_substr($error, 0, 1000), 'next_attempt_at' => now()->addMinutes(self::delay((int) $doc->attempts))])->save();
        if ($doc->model === 65 && $doc->emission_type === 1 && $doc->status === 'signed') {
            return $this->toOffline($doc, $emitter, 'SEFAZ sem resposta no momento da venda');
        }

        return $doc;
    }

    /** Refaz a NFC-e em contingência off-line: mesmo número, tpEmis 9, nova chave e nova assinatura. */
    public function toOffline(FiscalDocument $doc, FiscalEmitter $emitter, string $reason): FiscalDocument
    {
        $order = SalesOrder::withoutGlobalScopes()->with(['items.product.unit', 'customer', 'branch'])->findOrFail($doc->source_id);
        $built = $this->builder->fromSalesOrder($order, $emitter, 65, $doc->series, $doc->number, $doc->issued_at, ['type' => 9, 'since' => now(), 'reason' => $reason]);
        $signed = $this->emitters->tools($emitter, 65)->signNFe($built['xml']);
        $this->log($doc, 'offline', ['request' => $doc->xml, 'response' => ''], null, $reason, ['previous_access_key' => $doc->access_key]);
        $doc->forceFill(['previous_access_key' => $doc->access_key, 'access_key' => $built['key'], 'xml' => $signed, 'emission_type' => 9, 'status' => 'contingency',
            'status_message' => 'Emitida em contingência off-line: será enviada quando a SEFAZ voltar.'])->save();

        return $doc;
    }

    private function registerEpec(FiscalDocument $doc, FiscalEmitter $emitter): FiscalDocument
    {
        try {
            $result = $this->sefaz->epec($emitter, $doc->xml, (string) $emitter->contingency_reason);
            $response = new SefazResponse($result['response']);
        } catch (SefazUnavailable $e) {
            return $this->unavailable($doc, $emitter, $e->getMessage());
        }
        $event = $response->eventResult();
        $code = $event['code'] ?? $response->code();
        $message = $event['message'] ?? $response->message();
        $this->log($doc, 'epec', $result, $code, $message, [], $event['protocol'] ?? null);
        if (in_array($code, SefazResponse::EVENT_OK, true)) {
            $doc->forceFill(['status' => 'contingency', 'status_code' => (int) $code, 'status_message' => 'EPEC registrado: a nota pode circular e será autorizada quando a SEFAZ voltar.',
                'next_attempt_at' => now()->addMinutes(5), 'last_error' => null])->save();
        } else {
            $doc->forceFill(['status' => 'rejected', 'status_code' => (int) $code, 'status_message' => mb_substr("EPEC recusado: {$message}", 0, 255), 'next_attempt_at' => null])->save();
        }

        return $doc;
    }

    private function emitterOf(FiscalDocument $doc): FiscalEmitter
    {
        return FiscalEmitter::withoutGlobalScopes()->with('branch')->where('branch_id', $doc->branch_id)->firstOrFail();
    }

    /** @param  array{request: string, response: string, proc?: ?string}  $result */
    private function log(FiscalDocument $doc, string $type, array $result, ?string $code, string $message, array $payload = [], ?string $protocol = null): void
    {
        FiscalDocumentEvent::withoutGlobalScopes()->create([
            'tenant_id' => $doc->tenant_id, 'document_id' => $doc->id, 'type' => $type, 'sequence' => 1, 'payload' => $payload ?: null,
            'request_xml' => $result['request'], 'response_xml' => $result['proc'] ?? $result['response'], 'status' => $code === null ? 'info' : 'done',
            'status_code' => $code !== null && is_numeric($code) ? (int) $code : null, 'status_message' => mb_substr($message, 0, 255), 'protocol' => $protocol, 'user_id' => Auth::id(),
        ]);
    }

    private static function delay(int $attempts): int
    {
        return self::RETRY_MINUTES[min(max($attempts - 1, 0), count(self::RETRY_MINUTES) - 1)];
    }
}
