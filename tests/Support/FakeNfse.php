<?php

namespace Tests\Support;

use App\Modules\Fiscal\Models\FiscalEmitter;
use App\Modules\Fiscal\Nfse\NfseClient;
use App\Modules\Fiscal\Nfse\NfseUnavailable;

/**
 * API nacional da NFS-e simulada: devolve a NFS-e (chave de 50 dígitos, XML compactado) para a DPS recebida,
 * recusa com a lista de erros do formato oficial ou fica fora do ar. Guarda as DPS recebidas para os testes.
 *
 * Comportamentos ($send): ok · rejected · unavailable · server_error.
 */
class FakeNfse implements NfseClient
{
    /** @var list<string> */
    public array $send = [];

    public int $eventStatus = 201;

    /** @var list<string> DPS assinadas recebidas */
    public array $received = [];

    /** @var list<string> */
    public array $events = [];

    private int $number = 0;

    public function send(FiscalEmitter $emitter, string $signedDps): array
    {
        $behavior = array_shift($this->send) ?? 'ok';
        if ($behavior === 'unavailable') {
            throw new NfseUnavailable('Tempo esgotado (simulado)');
        }
        if ($behavior === 'server_error') {
            return ['status' => 503, 'body' => '{"message":"Servico indisponivel"}'];
        }
        $this->received[] = $signedDps;
        if ($behavior === 'rejected') {
            return ['status' => 400, 'body' => json_encode(['erros' => [['Codigo' => 'E0312', 'Descricao' => 'Codigo de tributacao nacional inexistente']]])];
        }
        preg_match('/Id="DPS(\d{7})\d(\d{14})/', $signedDps, $m);
        $n = ++$this->number;
        $key = $m[1].'2'.'2'.$m[2].str_pad((string) $n, 13, '0', STR_PAD_LEFT).now()->format('ym').str_pad((string) random_int(1, 999999999), 9, '0', STR_PAD_LEFT).'7';
        $nfse = "<NFSe xmlns=\"http://www.sped.fazenda.gov.br/nfse\" versao=\"1.00\"><infNFSe Id=\"NFS{$key}\"><nNFSe>{$n}</nNFSe><DPS>simulada</DPS></infNFSe></NFSe>";

        return ['status' => 201, 'body' => json_encode(['tipoAmbiente' => 2, 'versaoAplicativo' => 'SIMULADA', 'dataHoraProcessamento' => now()->format('Y-m-d\TH:i:sP'),
            'idDps' => 'DPS', 'chaveAcesso' => $key, 'nfseXmlGZipB64' => base64_encode(gzencode($nfse)), 'alertas' => []])];
    }

    public function consult(FiscalEmitter $emitter, string $accessKey): array
    {
        return ['status' => 200, 'body' => json_encode(['chaveAcesso' => $accessKey])];
    }

    public function event(FiscalEmitter $emitter, string $accessKey, string $signedEvent): array
    {
        $this->events[] = $signedEvent;

        return $this->eventStatus === 201
            ? ['status' => 201, 'body' => json_encode(['eventoXmlGZipB64' => base64_encode(gzencode('<evento>cancelamento registrado</evento>'))])]
            : ['status' => $this->eventStatus, 'body' => json_encode(['erros' => [['Codigo' => 'E1235', 'Descricao' => 'Prazo de cancelamento expirado']]])];
    }

    public function danfse(FiscalEmitter $emitter, string $accessKey): string
    {
        return "%PDF-1.4 DANFSe simulado {$accessKey}";
    }
}
