<?php

namespace Tests\Unit\Fiscal;

use App\Modules\Fiscal\Support\Uf;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Alíquota interestadual de ICMS (Resolução do Senado 22/1989). */
class UfTest extends TestCase
{
    #[TestWith(['SP', 'GO', '7.0000'])] // Sul/Sudeste (exceto ES) → N/NE/CO/ES
    #[TestWith(['PR', 'DF', '7.0000'])]
    #[TestWith(['MG', 'ES', '7.0000'])]
    #[TestWith(['GO', 'SP', '12.0000'])] // do CO para o Sul/Sudeste
    #[TestWith(['GO', 'DF', '12.0000'])]
    #[TestWith(['DF', 'GO', '12.0000'])]
    #[TestWith(['SP', 'RJ', '12.0000'])] // entre Sul/Sudeste
    #[TestWith(['ES', 'GO', '12.0000'])] // ES não é origem de 7%
    public function test_aliquota_interestadual(string $origin, string $destination, string $rate): void
    {
        $this->assertSame($rate, Uf::interstateRate($origin, $destination));
    }

    public function test_sao_27_ufs(): void
    {
        $this->assertCount(27, Uf::all());
        $this->assertFalse(Uf::isValid('XX'));
    }
}
