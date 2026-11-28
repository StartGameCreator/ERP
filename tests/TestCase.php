<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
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
