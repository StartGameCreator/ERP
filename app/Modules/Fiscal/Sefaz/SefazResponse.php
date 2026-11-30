<?php

namespace App\Modules\Fiscal\Sefaz;

use DOMDocument;
use DOMElement;

/**
 * Leitura das respostas da SEFAZ: código e motivo do lote/serviço, recibo, e o protocolo da nota ou do evento.
 * Códigos (MOC 7.0): 100/150/120 autorizada · 110/205/301/302/303 denegada · 103 lote recebido · 104 lote processado ·
 * 105 em processamento · 107 serviço em operação · 108/109 serviço paralisado · 135/136/155 evento registrado ·
 * 102 inutilização homologada · 204/539 duplicidade.
 */
final class SefazResponse
{
    public const AUTHORIZED = ['100', '150', '120'];

    public const DENIED = ['110', '205', '301', '302', '303'];

    public const EVENT_OK = ['135', '136', '155'];

    private DOMDocument $dom;

    public function __construct(public readonly string $xml)
    {
        $this->dom = new DOMDocument;
        if ($xml === '' || @$this->dom->loadXML($xml, LIBXML_NONET) === false) {
            throw new SefazUnavailable('Resposta da SEFAZ vazia ou inválida.');
        }
    }

    /** cStat/xMotivo do nível de cima (lote, serviço, consulta). */
    public function code(): string
    {
        return $this->first('cStat') ?? '';
    }

    public function message(): string
    {
        return $this->first('xMotivo') ?? '';
    }

    public function receipt(): ?string
    {
        return $this->first('nRec');
    }

    /** Protocolo da nota (protNFe/infProt). @return ?array{code: string, message: string, protocol: ?string, key: ?string, received_at: ?string} */
    public function noteProtocol(): ?array
    {
        $info = $this->dom->getElementsByTagName('infProt')->item(0);

        return $info instanceof DOMElement ? $this->protocolFrom($info, 'chNFe') : null;
    }

    /** Resultado do evento (retEvento/infEvento) ou da inutilização (retInutNFe/infInut). @return ?array{code: string, message: string, protocol: ?string, key: ?string, received_at: ?string} */
    public function eventResult(): ?array
    {
        foreach (['retEvento' => 'infEvento', 'retInutNFe' => 'infInut'] as $wrapper => $tag) {
            $ret = $this->dom->getElementsByTagName($wrapper)->item(0);
            if ($ret instanceof DOMElement && ($info = $ret->getElementsByTagName($tag)->item(0)) instanceof DOMElement) {
                return $this->protocolFrom($info, 'chNFe');
            }
        }

        return null;
    }

    /** @return array{code: string, message: string, protocol: ?string, key: ?string, received_at: ?string} */
    private function protocolFrom(DOMElement $info, string $keyTag): array
    {
        $get = fn (string $tag) => ($n = $info->getElementsByTagName($tag)->item(0)) ? trim($n->nodeValue) : null;

        return ['code' => (string) $get('cStat'), 'message' => (string) $get('xMotivo'), 'protocol' => $get('nProt'), 'key' => $get($keyTag),
            'received_at' => $get('dhRecbto') ?? $get('dhRegEvento')];
    }

    private function first(string $tag): ?string
    {
        $node = $this->dom->getElementsByTagName($tag)->item(0);

        return $node ? trim($node->nodeValue) : null;
    }
}
