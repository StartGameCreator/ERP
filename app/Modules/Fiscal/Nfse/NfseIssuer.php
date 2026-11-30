<?php

namespace App\Modules\Fiscal\Nfse;

use App\Modules\Audit\Services\AuditService;
use App\Modules\Fiscal\Models\FiscalDocument;
use App\Modules\Fiscal\Models\FiscalDocumentEvent;
use App\Modules\Fiscal\Models\FiscalEmitter;
use App\Modules\Fiscal\Services\EmitterService;
use App\Modules\Fiscal\Services\FiscalProfileService;
use App\Modules\Trade\Models\SalesOrder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use NFePHP\Common\Certificate;
use NFePHP\Common\Signer;

/**
 * NFS-e pelo Padrão Nacional (Fase 9.4C).
 *
 * Emitir: os serviços de um pedido faturado viram uma DPS por código de tributação nacional (cTribNac); cada DPS é
 * numerada (série/número da filial), assinada (infDPS) e enviada na hora à API nacional, que devolve a NFS-e (chave
 * de 50 dígitos). Sem resposta: a DPS fica "assinada" e o agendador reenvia (não há contingência na NFS-e nacional).
 * Recusada: "rejeitada" com os códigos de erro; o pedido pode emitir de novo.
 * Cancelar: evento 101101 (pedido de registro de evento) com o motivo.
 * Guardada em fiscal_documents com model = 99 (código interno: NFS-e).
 */
class NfseIssuer
{
    public const MODEL = 99;

    /** Motivos de cancelamento (cMotivo): 1 erro na emissão, 2 serviço não prestado, 9 outros. */
    public const CANCEL_REASONS = ['1' => 'Erro na emissão', '2' => 'Serviço não prestado', '9' => 'Outros'];

    public function __construct(private EmitterService $emitters, private DpsBuilder $builder, private NfseClient $client, private FiscalProfileService $profiles) {}

    /** @return list<FiscalDocument> */
    public function fromSalesOrder(SalesOrder $order): array
    {
        if ($order->type !== 'order' || $order->status !== 'invoiced' || $order->taxes_frozen_at === null) {
            throw ValidationException::withMessages(['sales_order_id' => 'A NFS-e é emitida a partir de um pedido faturado com o módulo fiscal.']);
        }
        $order->loadMissing(['items.product', 'branch', 'customer']);
        $services = $order->items->filter(fn ($i) => $i->product?->type === 'service');
        if ($services->isEmpty()) {
            throw ValidationException::withMessages(['model' => 'Este pedido não tem serviços: emita NF-e ou NFC-e.']);
        }
        $existing = FiscalDocument::query()->where('source_type', 'sales_order')->where('source_id', $order->id)->where('model', self::MODEL)
            ->whereNotIn('status', ['rejected'])->first();
        if ($existing !== null) {
            throw ValidationException::withMessages(['sales_order_id' => "Este pedido já tem NFS-e (DPS {$existing->number}, ".FiscalDocument::STATUSES[$existing->status].').']);
        }
        $emitter = $this->emitters->for($order->branch);
        $certificate = $this->certificate($emitter);
        $regime = $this->profiles->current($order->tenant_id, $order->invoiced_at ?? now())?->regime ?? 'simples';
        $taxes = DB::table('document_taxes')->where('document_type', 'sales_order')->where('document_id', $order->id)->get()->groupBy('item_id');
        foreach ($services as $item) {
            $item->taxes = ($taxes[$item->id] ?? collect())->keyBy('tax');
        }

        $documents = DB::transaction(function () use ($order, $emitter, $certificate, $regime, $services) {
            $created = [];
            foreach ($services->groupBy(fn ($i) => (string) $i->product->national_tax_code) as $group) {
                $number = (int) DB::selectOne('UPDATE fiscal_emitters SET nfse_next_number = nfse_next_number + 1, updated_at = now() WHERE id = ? RETURNING nfse_series AS series, nfse_next_number - 1 AS number', [$emitter->id])->number;
                $series = (int) $emitter->nfse_series;
                $issuedAt = now();
                $built = $this->builder->build($order->branch, $emitter, $order->customer, $regime, $group->values(), $series, $number, $issuedAt);
                $signed = Signer::sign($certificate, $built['xml'], 'infDPS', 'Id', OPENSSL_ALGO_SHA256);
                $created[] = FiscalDocument::create([
                    'tenant_id' => $order->tenant_id, 'branch_id' => $order->branch_id, 'model' => self::MODEL, 'series' => $series, 'number' => $number,
                    'access_key' => $built['id'], 'environment' => $emitter->environment, 'emission_type' => 1, 'status' => 'signed',
                    'source_type' => 'sales_order', 'source_id' => $order->id, 'operation_id' => $order->fiscal_operation_id,
                    'recipient_name' => $order->customer?->name, 'recipient_document' => $order->customer?->document, 'total_cents' => $built['total_cents'],
                    'issued_at' => $issuedAt, 'xml' => $signed, 'user_id' => Auth::id(), 'next_attempt_at' => now()->addMinutes(2),
                ]);
            }

            return $created;
        });

        return array_map(fn (FiscalDocument $d) => $this->transmit($d), $documents);
    }

    /** Envia (ou reenvia) a DPS. Nunca lança por causa da API: o resultado fica na nota. */
    public function transmit(FiscalDocument $doc): FiscalDocument
    {
        if ($doc->status !== 'signed') {
            return $doc;
        }
        $emitter = $this->emitterOf($doc);
        try {
            $result = $this->client->send($emitter, $doc->xml);
        } catch (NfseUnavailable $e) {
            $attempts = (int) $doc->attempts + 1;
            $doc->forceFill(['attempts' => $attempts, 'last_error' => mb_substr($e->getMessage(), 0, 1000),
                'next_attempt_at' => now()->addMinutes([1, 5, 15, 30, 60][min($attempts - 1, 4)])])->save();

            return $doc;
        }
        $body = json_decode($result['body'], true) ?? [];
        $this->log($doc, 'authorize', $doc->xml, $result['body'], (string) $result['status'], $result['status'] === 201 ? 'NFS-e gerada' : self::errors($body));
        if ($result['status'] === 201 && isset($body['chaveAcesso'])) {
            $xml = isset($body['nfseXmlGZipB64']) ? (string) gzdecode(base64_decode($body['nfseXmlGZipB64'])) : null;
            $doc->forceFill(['status' => 'authorized', 'access_key' => $body['chaveAcesso'], 'authorized_xml' => $xml, 'protocol' => self::tag($xml, 'nNFSe'),
                'authorized_at' => isset($body['dataHoraProcessamento']) ? now()->parse($body['dataHoraProcessamento']) : now(), 'status_code' => 100,
                'status_message' => mb_substr('NFS-e gerada'.(($body['alertas'] ?? []) !== [] ? ' — alertas: '.self::errors(['erros' => $body['alertas']]) : ''), 0, 255),
                'attempts' => (int) $doc->attempts + 1, 'last_error' => null, 'next_attempt_at' => null])->save();

            return $doc;
        }
        if ($result['status'] >= 500) {
            $doc->forceFill(['attempts' => (int) $doc->attempts + 1, 'last_error' => mb_substr("HTTP {$result['status']}: ".self::errors($body), 0, 1000), 'next_attempt_at' => now()->addMinutes(5)])->save();

            return $doc;
        }
        $doc->forceFill(['status' => 'rejected', 'status_code' => $result['status'], 'status_message' => mb_substr(self::errors($body), 0, 255),
            'attempts' => (int) $doc->attempts + 1, 'next_attempt_at' => null, 'last_error' => null])->save();

        return $doc;
    }

    public function cancel(FiscalDocument $doc, string $reason, string $justification): FiscalDocument
    {
        if ($doc->status !== 'authorized') {
            throw ValidationException::withMessages(['document' => 'Só é possível cancelar NFS-e gerada.']);
        }
        $emitter = $this->emitterOf($doc);
        $cnpj = preg_replace('/\D/', '', (string) $emitter->branch->cnpj);
        $xml = '<pedRegEvento xmlns="'.DpsBuilder::NS.'" versao="'.DpsBuilder::VERSION.'"><infPedReg Id="PRE'.$doc->access_key.'101101">'
            .'<tpAmb>'.$emitter->environment.'</tpAmb><verAplic>ERP-WL 1.0</verAplic><dhEvento>'.now()->format('Y-m-d\TH:i:sP').'</dhEvento>'
            ."<CNPJAutor>{$cnpj}</CNPJAutor><chNFSe>{$doc->access_key}</chNFSe><nPedRegEvento>1</nPedRegEvento>"
            .'<e101101><xDesc>Cancelamento de NFS-e</xDesc><cMotivo>'.$reason.'</cMotivo><xMotivo>'.htmlspecialchars($justification, ENT_XML1).'</xMotivo></e101101>'
            .'</infPedReg></pedRegEvento>';
        $signed = Signer::sign($this->certificate($emitter), $xml, 'infPedReg', 'Id', OPENSSL_ALGO_SHA256);
        try {
            $result = $this->client->event($emitter, $doc->access_key, $signed);
        } catch (NfseUnavailable $e) {
            throw ValidationException::withMessages(['document' => 'A API nacional da NFS-e não respondeu. Tente de novo em alguns minutos.']);
        }
        $body = json_decode($result['body'], true) ?? [];
        $ok = in_array($result['status'], [200, 201], true);
        $this->log($doc, 'cancel', $signed, isset($body['eventoXmlGZipB64']) ? (string) gzdecode(base64_decode($body['eventoXmlGZipB64'])) : $result['body'],
            (string) $result['status'], $ok ? 'Cancelamento registrado' : self::errors($body), ['reason' => $reason, 'justification' => $justification]);
        if (! $ok) {
            throw ValidationException::withMessages(['document' => 'Cancelamento recusado: '.self::errors($body)]);
        }
        $doc->forceFill(['status' => 'canceled', 'canceled_at' => now(), 'status_message' => 'NFS-e cancelada'])->save();
        AuditService::record('fiscal_document.canceled', $doc, [], ['reason' => $reason, 'justification' => $justification]);

        return $doc;
    }

    public function danfse(FiscalDocument $doc): string
    {
        if ($doc->status !== 'authorized' && $doc->status !== 'canceled') {
            throw ValidationException::withMessages(['document' => 'O DANFSe só existe para NFS-e gerada.']);
        }
        try {
            return $this->client->danfse($this->emitterOf($doc), $doc->access_key);
        } catch (NfseUnavailable $e) {
            throw ValidationException::withMessages(['document' => $e->getMessage()]);
        }
    }

    private function certificate(FiscalEmitter $emitter): Certificate
    {
        if (! $emitter->hasCertificate()) {
            throw ValidationException::withMessages(['certificate' => "A filial {$emitter->branch->name} não tem certificado digital A1 cadastrado."]);
        }

        return Certificate::readPfx(base64_decode($emitter->certificate_pfx), $emitter->certificate_password);
    }

    private function emitterOf(FiscalDocument $doc): FiscalEmitter
    {
        return FiscalEmitter::withoutGlobalScopes()->with('branch')->where('branch_id', $doc->branch_id)->firstOrFail();
    }

    private function log(FiscalDocument $doc, string $type, string $request, string $response, string $code, string $message, array $payload = []): void
    {
        FiscalDocumentEvent::withoutGlobalScopes()->create([
            'tenant_id' => $doc->tenant_id, 'document_id' => $doc->id, 'type' => $type, 'sequence' => 1, 'payload' => $payload ?: null,
            'request_xml' => $request, 'response_xml' => $response, 'status' => in_array($code, ['200', '201'], true) ? 'done' : 'refused',
            'status_code' => is_numeric($code) ? (int) $code : null, 'status_message' => mb_substr($message, 0, 255), 'user_id' => Auth::id(),
        ]);
    }

    /** "E0001 – descrição; E0002 – …" a partir do JSON de erro da API. */
    private static function errors(array $body): string
    {
        $list = $body['erros'] ?? $body['errors'] ?? [];

        return $list === [] ? ($body['message'] ?? 'Recusada pela API nacional') : implode('; ', array_map(
            fn ($e) => trim(($e['Codigo'] ?? $e['codigo'] ?? '').' – '.($e['Descricao'] ?? $e['descricao'] ?? '')), $list));
    }

    private static function tag(?string $xml, string $tag): ?string
    {
        return $xml !== null && preg_match("/<{$tag}>([^<]+)<\\/{$tag}>/", $xml, $m) ? $m[1] : null;
    }
}
