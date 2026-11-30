<?php

namespace App\Modules\Tenants\Contracts;

/** Consulta de DNS (substituída por um falso nos testes). */
interface DnsResolver
{
    /** @return array<int,string> valores dos registros TXT do nome */
    public function txtRecords(string $name): array;
}
