<?php

namespace Tests\Support;

use App\Modules\Fiscal\Models\FiscalEmitter;
use App\Modules\Fiscal\Sefaz\SefazClient;
use App\Modules\Fiscal\Sefaz\SefazUnavailable;
use DOMDocument;

/**
 * SEFAZ simulada para os testes: responde como a real (retEnviNFe, protNFe com o digVal e a chave da nota,
 * retEvento, retInutNFe), sem rede. Por padrão autoriza tudo; os testes enfileiram outros comportamentos.
 *
 * Comportamentos do envio ($authorize): authorized · rejected · denied · unavailable · paralyzed · duplicate (204) · duplicate_key (539).
 */
class FakeSefaz implements SefazClient
{
    /** @var list<string> próximos comportamentos do envio (vazio = authorized) */
    public array $authorize = [];

    /** Status do serviço e da comunicação em geral. */
    public bool $online = true;

    /** Código dos eventos (cancelamento, CC-e, EPEC) e da inutilização (102 = homologada). */
    public string $eventCode = '135';

    public string $voidCode = '102';

    /** @var array<string, string> chave → XML assinado que a SEFAZ "tem" autorizado */
    public array $known = [];

    /** @var array<string, string> recibo → XML enviado */
    private array $receipts = [];

    /** @var list<array{0: string, 1: array<int, mixed>}> */
    public array $calls = [];

    private int $protocol = 152260000000000;

    public function status(FiscalEmitter $emitter, int $model, int $emissionType = 1): array
    {
        $this->calls[] = ['status', [$model, $emissionType]];
        $this->ensureOnline();

        return $this->wrap('<retConsStatServ versao="4.00"><tpAmb>2</tpAmb><cStat>107</cStat><xMotivo>Servico em Operacao</xMotivo></retConsStatServ>');
    }

    public function authorize(FiscalEmitter $emitter, int $model, string $signedXml, bool $synchronous, int $emissionType = 1): array
    {
        $behavior = array_shift($this->authorize) ?? 'authorized';
        $this->calls[] = ['authorize', [$model, $synchronous, $emissionType, $behavior]];
        $this->ensureOnline();
        if ($behavior === 'unavailable') {
            throw new SefazUnavailable('Tempo esgotado (simulado)');
        }
        if ($behavior === 'paralyzed') {
            return $this->wrap('<retEnviNFe versao="4.00"><cStat>108</cStat><xMotivo>Servico Paralisado Momentaneamente</xMotivo></retEnviNFe>');
        }
        if (! $synchronous && $behavior === 'authorized') {
            $receipt = (string) random_int(100000000000000, 999999999999999);
            $this->receipts[$receipt] = $signedXml;

            return $this->wrap("<retEnviNFe versao=\"4.00\"><cStat>103</cStat><xMotivo>Lote recebido com sucesso</xMotivo><infRec><nRec>{$receipt}</nRec></infRec></retEnviNFe>");
        }
        [$code, $message] = match ($behavior) {
            'rejected' => ['778', 'Rejeicao: Informado NCM inexistente'],
            'denied' => ['302', 'Uso Denegado: Irregularidade fiscal do destinatario'],
            'duplicate' => ['204', 'Duplicidade de NF-e'],
            'duplicate_key' => ['539', 'Duplicidade de NF-e com diferenca na Chave de Acesso'],
            default => ['100', 'Autorizado o uso da NF-e'],
        };
        if ($code === '100') {
            $this->known[self::key($signedXml)] = $signedXml;
        }

        return $this->wrap('<retEnviNFe versao="4.00"><cStat>104</cStat><xMotivo>Lote processado</xMotivo>'.$this->prot($signedXml, $code, $message).'</retEnviNFe>');
    }

    public function receipt(FiscalEmitter $emitter, int $model, string $receipt, int $emissionType = 1): array
    {
        $this->calls[] = ['receipt', [$receipt]];
        $this->ensureOnline();
        $xml = $this->receipts[$receipt];
        $this->known[self::key($xml)] = $xml;

        return $this->wrap('<retConsReciNFe versao="4.00"><cStat>104</cStat><xMotivo>Lote processado</xMotivo>'.$this->prot($xml, '100', 'Autorizado o uso da NF-e').'</retConsReciNFe>');
    }

    public function consult(FiscalEmitter $emitter, int $model, string $accessKey): array
    {
        $this->calls[] = ['consult', [$accessKey]];
        $this->ensureOnline();
        if (! isset($this->known[$accessKey])) {
            return $this->wrap('<retConsSitNFe versao="4.00"><cStat>217</cStat><xMotivo>Rejeicao: NF-e nao consta na base de dados da SEFAZ</xMotivo></retConsSitNFe>');
        }

        return $this->wrap('<retConsSitNFe versao="4.00"><cStat>100</cStat><xMotivo>Autorizado o uso da NF-e</xMotivo>'.$this->prot($this->known[$accessKey], '100', 'Autorizado o uso da NF-e').'</retConsSitNFe>');
    }

    public function cancel(FiscalEmitter $emitter, int $model, string $accessKey, string $protocol, string $justification): array
    {
        $this->calls[] = ['cancel', [$accessKey, $protocol, $justification]];

        return $this->event($accessKey, '110111');
    }

    public function correction(FiscalEmitter $emitter, string $accessKey, string $text, int $sequence): array
    {
        $this->calls[] = ['correction', [$accessKey, $text, $sequence]];

        return $this->event($accessKey, '110110');
    }

    public function void(FiscalEmitter $emitter, int $model, int $series, int $from, int $to, string $justification): array
    {
        $this->calls[] = ['void', [$model, $series, $from, $to]];
        $this->ensureOnline();
        $message = $this->voidCode === '102' ? 'Inutilizacao de numero homologado' : 'Rejeicao: Numero ja utilizado';
        $response = "<retInutNFe versao=\"4.00\"><infInut><tpAmb>2</tpAmb><cStat>{$this->voidCode}</cStat><xMotivo>{$message}</xMotivo><nProt>{$this->nextProtocol()}</nProt></infInut></retInutNFe>";

        return ['request' => '<inutNFe/>', 'response' => $response, 'proc' => $this->voidCode === '102' ? "<procInutNFe>{$response}</procInutNFe>" : null];
    }

    public function epec(FiscalEmitter $emitter, string $signedXml, string $reason): array
    {
        $this->calls[] = ['epec', [self::key($signedXml)]];

        return $this->event(self::key($signedXml), '110140', '136');
    }

    /** @return array{request: string, response: string, proc: ?string} */
    private function event(string $key, string $type, ?string $okCode = null): array
    {
        $this->ensureOnline();
        $code = $this->eventCode === '135' && $okCode ? $okCode : $this->eventCode;
        $ok = in_array($code, ['135', '136', '155'], true);
        $message = $ok ? 'Evento registrado e vinculado a NF-e' : 'Rejeicao: Prazo de cancelamento superior ao previsto na legislacao';
        $response = '<retEnvEvento versao="1.00"><cStat>128</cStat><xMotivo>Lote de Evento Processado</xMotivo><retEvento versao="1.00"><infEvento><tpAmb>2</tpAmb>'
            ."<cStat>{$code}</cStat><xMotivo>{$message}</xMotivo><chNFe>{$key}</chNFe><tpEvento>{$type}</tpEvento><dhRegEvento>".now()->format('Y-m-d\TH:i:sP').'</dhRegEvento>'
            .($ok ? "<nProt>{$this->nextProtocol()}</nProt>" : '').'</infEvento></retEvento></retEnvEvento>';

        return ['request' => "<envEvento><evento><infEvento><chNFe>{$key}</chNFe><tpEvento>{$type}</tpEvento></infEvento></evento></envEvento>", 'response' => $response,
            'proc' => $ok ? "<procEventoNFe>{$response}</procEventoNFe>" : null];
    }

    private function prot(string $signedXml, string $code, string $message): string
    {
        $dom = new DOMDocument;
        $dom->loadXML($signedXml);
        $digest = $dom->getElementsByTagName('DigestValue')->item(0)->nodeValue;
        $authorized = in_array($code, ['100', '110', '302'], true);

        return '<protNFe versao="4.00"><infProt><tpAmb>2</tpAmb><verAplic>SIMULADA</verAplic><chNFe>'.self::key($signedXml).'</chNFe><dhRecbto>'.now()->format('Y-m-d\TH:i:sP').'</dhRecbto>'
            .($authorized ? "<nProt>{$this->nextProtocol()}</nProt>" : '')."<digVal>{$digest}</digVal><cStat>{$code}</cStat><xMotivo>{$message}</xMotivo></infProt></protNFe>";
    }

    /** @return array{request: string, response: string} */
    private function wrap(string $response): array
    {
        return ['request' => '<simulado/>', 'response' => $response];
    }

    private function ensureOnline(): void
    {
        if (! $this->online) {
            throw new SefazUnavailable('Falha de comunicação (simulada)');
        }
    }

    private function nextProtocol(): string
    {
        return (string) ++$this->protocol;
    }

    public static function key(string $signedXml): string
    {
        preg_match('/Id="NFe(\d{44})"/', $signedXml, $m);

        return $m[1];
    }
}
