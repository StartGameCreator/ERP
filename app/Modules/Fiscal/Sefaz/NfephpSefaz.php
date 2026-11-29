<?php

namespace App\Modules\Fiscal\Sefaz;

use App\Modules\Fiscal\Models\FiscalEmitter;
use App\Modules\Fiscal\Services\EmitterService;
use NFePHP\Common\Exception\SoapException;
use NFePHP\NFe\Complements;
use NFePHP\NFe\Factories\Contingency;
use NFePHP\NFe\Tools;
use Throwable;

/**
 * SEFAZ real, pela biblioteca nfephp-org/sped-nfe (SOAP 1.2 com o certificado A1 da filial).
 * A rota da SVC (tpEmis 6 SVC-AN / 7 SVC-RS) e do EPEC (Ambiente Nacional) é escolhida pela forma de emissão da nota.
 */
class NfephpSefaz implements SefazClient
{
    public function __construct(private EmitterService $emitters) {}

    public function status(FiscalEmitter $emitter, int $model, int $emissionType = 1): array
    {
        return $this->call($emitter, $model, $emissionType, fn (Tools $t) => $t->sefazStatus('', null, $emissionType === 1));
    }

    public function authorize(FiscalEmitter $emitter, int $model, string $signedXml, bool $synchronous, int $emissionType = 1): array
    {
        // Nota em EPEC (tpEmis 4) é autorizada depois pela própria SEFAZ da UF, não pela SVC.
        return $this->call($emitter, $model, $emissionType === 4 ? 1 : $emissionType, function (Tools $t) use ($signedXml, $synchronous) {
            $resigned = [];

            return $t->sefazEnviaLote([$signedXml], (string) random_int(1, 999999999999999), $synchronous ? 1 : 0, false, $resigned);
        });
    }

    public function receipt(FiscalEmitter $emitter, int $model, string $receipt, int $emissionType = 1): array
    {
        return $this->call($emitter, $model, $emissionType, fn (Tools $t) => $t->sefazConsultaRecibo($receipt));
    }

    public function consult(FiscalEmitter $emitter, int $model, string $accessKey): array
    {
        return $this->call($emitter, $model, 1, fn (Tools $t) => $t->sefazConsultaChave($accessKey));
    }

    public function cancel(FiscalEmitter $emitter, int $model, string $accessKey, string $protocol, string $justification): array
    {
        return $this->withProc($this->call($emitter, $model, 1, fn (Tools $t) => $t->sefazCancela($accessKey, $justification, $protocol)));
    }

    public function correction(FiscalEmitter $emitter, string $accessKey, string $text, int $sequence): array
    {
        return $this->withProc($this->call($emitter, 55, 1, fn (Tools $t) => $t->sefazCCe($accessKey, $text, $sequence)));
    }

    public function void(FiscalEmitter $emitter, int $model, int $series, int $from, int $to, string $justification): array
    {
        return $this->withProc($this->call($emitter, $model, 1, fn (Tools $t) => $t->sefazInutiliza($series, $from, $to, $justification)));
    }

    public function epec(FiscalEmitter $emitter, string $signedXml, string $reason): array
    {
        return $this->withProc($this->call($emitter, 55, 4, function (Tools $t) use ($signedXml) {
            $xml = $signedXml;

            return $t->sefazEPEC($xml);
        }, $reason));
    }

    /**
     * @param  callable(Tools): string  $operation
     * @return array{request: string, response: string}
     */
    private function call(FiscalEmitter $emitter, int $model, int $emissionType, callable $operation, string $reason = 'Contingencia ativada pelo emissor'): array
    {
        $tools = $this->emitters->tools($emitter, $model);
        $type = [4 => 'EPEC', 6 => 'SVCAN', 7 => 'SVCRS'][$emissionType] ?? null;
        if ($type !== null) {
            $tools->contingency = new Contingency((string) json_encode(['type' => $type, 'motive' => $reason, 'timestamp' => time(), 'tpEmis' => $emissionType]));
        }
        try {
            $response = $operation($tools);
        } catch (SoapException $e) {
            throw new SefazUnavailable('Sem comunicação com a SEFAZ: '.mb_substr($e->getMessage(), 0, 500), 0, $e);
        } catch (Throwable $e) {
            if (str_contains(strtolower($e->getMessage()), 'curl') || str_contains(strtolower($e->getMessage()), 'timeout')) {
                throw new SefazUnavailable('Sem comunicação com a SEFAZ: '.mb_substr($e->getMessage(), 0, 500), 0, $e);
            }
            throw $e;
        }

        return ['request' => (string) $tools->lastRequest, 'response' => $response];
    }

    /** @param  array{request: string, response: string}  $result @return array{request: string, response: string, proc: ?string} */
    private function withProc(array $result): array
    {
        try {
            $proc = Complements::toAuthorize($result['request'], $result['response']);
        } catch (Throwable) {
            $proc = null; // evento recusado: não há XML de distribuição
        }

        return $result + ['proc' => $proc];
    }
}
