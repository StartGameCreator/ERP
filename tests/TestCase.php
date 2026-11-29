<?php

namespace Tests;

use App\Modules\Fiscal\Nfse\NfseClient;
use App\Modules\Fiscal\Sefaz\SefazClient;
use App\Modules\Payments\Gateways\PaymentGateway;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;
use Tests\Support\FakeNfse;
use Tests\Support\FakePaymentGateway;
use Tests\Support\FakeSefaz;

abstract class TestCase extends BaseTestCase
{
    /** SEFAZ simulada: nenhum teste fala com a SEFAZ de verdade. */
    protected FakeSefaz $sefaz;

    protected FakeNfse $nfse;

    protected FakePaymentGateway $payments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sefaz = new FakeSefaz;
        $this->app->instance(SefazClient::class, $this->sefaz);
        $this->nfse = new FakeNfse;
        $this->app->instance(NfseClient::class, $this->nfse);
        $this->payments = new FakePaymentGateway;
        $this->app->instance(PaymentGateway::class, $this->payments);
    }

    /**
     * Trava de segurança: RefreshDatabase apaga e recria todas as tabelas. Só pode rodar num banco de TESTE
     * (nome terminado em "_test"). Variáveis de ambiente reais (ex.: dentro do contêiner) podem vencer o
     * phpunit.xml e apontar para o banco de desenvolvimento — aqui a suíte para antes de apagar qualquer coisa.
     * Roda depois de a aplicação subir e antes dos traits (RefreshDatabase).
     *
     * @return array<class-string, class-string>
     */
    protected function setUpTraits()
    {
        $connection = config('database.default');
        $database = (string) config("database.connections.{$connection}.database");
        if (! str_ends_with($database, '_test')) {
            throw new RuntimeException("Testes recusados: o banco \"{$database}\" não é de teste (deve terminar em _test). Rode com DB_DATABASE=erp_test.");
        }

        return parent::setUpTraits();
    }
}
