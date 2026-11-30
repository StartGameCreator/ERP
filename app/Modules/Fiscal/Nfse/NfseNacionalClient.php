<?php

namespace App\Modules\Fiscal\Nfse;

use App\Modules\Fiscal\Models\FiscalEmitter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Cliente HTTP da NFS-e nacional. Homologação = "produção restrita". A DPS e os eventos vão compactados (GZip) em
 * Base64 dentro do JSON. O certificado A1 é convertido para PEM em arquivos temporários só durante a chamada.
 * URLs e nomes dos campos conforme o manual da API (conferir na produção restrita antes de produzir).
 */
class NfseNacionalClient implements NfseClient
{
    private const SEFIN = [1 => 'https://sefin.nfse.gov.br/SefinNacional', 2 => 'https://sefin.producaorestrita.nfse.gov.br/SefinNacional'];

    private const ADN = [1 => 'https://adn.nfse.gov.br', 2 => 'https://adn.producaorestrita.nfse.gov.br'];

    public function send(FiscalEmitter $emitter, string $signedDps): array
    {
        return $this->call($emitter, fn (PendingRequest $http) => $http->post(self::SEFIN[$emitter->environment].'/nfse', ['dpsXmlGZipB64' => base64_encode(gzencode($signedDps))]));
    }

    public function consult(FiscalEmitter $emitter, string $accessKey): array
    {
        return $this->call($emitter, fn (PendingRequest $http) => $http->get(self::SEFIN[$emitter->environment]."/nfse/{$accessKey}"));
    }

    public function event(FiscalEmitter $emitter, string $accessKey, string $signedEvent): array
    {
        return $this->call($emitter, fn (PendingRequest $http) => $http->post(self::SEFIN[$emitter->environment]."/nfse/{$accessKey}/eventos",
            ['pedidoRegistroEventoXmlGZipB64' => base64_encode(gzencode($signedEvent))]));
    }

    public function danfse(FiscalEmitter $emitter, string $accessKey): string
    {
        $result = $this->call($emitter, fn (PendingRequest $http) => $http->accept('application/pdf')->get(self::ADN[$emitter->environment]."/danfse/{$accessKey}"));
        if ($result['status'] !== 200) {
            throw new NfseUnavailable("DANFSe indisponível no Ambiente Nacional (HTTP {$result['status']}).");
        }

        return $result['body'];
    }

    /**
     * @param  callable(PendingRequest): Response  $request
     * @return array{status: int, body: string}
     */
    private function call(FiscalEmitter $emitter, callable $request): array
    {
        if (! openssl_pkcs12_read(base64_decode((string) $emitter->certificate_pfx), $certs, (string) $emitter->certificate_password)) {
            throw new NfseUnavailable('Não foi possível abrir o certificado A1 da filial.');
        }
        $cert = tempnam(sys_get_temp_dir(), 'nfse-crt');
        $key = tempnam(sys_get_temp_dir(), 'nfse-key');
        file_put_contents($cert, $certs['cert']);
        file_put_contents($key, $certs['pkey']);
        try {
            $response = $request(Http::timeout(30)->acceptJson()->withOptions(['cert' => $cert, 'ssl_key' => $key]));

            return ['status' => $response->status(), 'body' => $response->body()];
        } catch (ConnectionException $e) {
            throw new NfseUnavailable('Sem comunicação com a API nacional da NFS-e: '.mb_substr($e->getMessage(), 0, 500), 0, $e);
        } finally {
            @unlink($cert);
            @unlink($key);
        }
    }
}
