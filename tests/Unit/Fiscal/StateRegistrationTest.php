<?php

namespace Tests\Unit\Fiscal;

use App\Modules\Fiscal\Support\StateRegistration;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Dígito verificador de IE de GO e DF (aviso, não bloqueio). */
class StateRegistrationTest extends TestCase
{
    #[TestWith(['GO', '109876547'])]
    #[TestWith(['GO', '101031051'])] // resto 1 dentro da faixa 10103105–10119997 → DV 1
    #[TestWith(['GO', '102000000'])] // resto 1 fora da faixa → DV 0
    #[TestWith(['DF', '0730000100109'])]
    public function test_ie_valida_confere(string $uf, string $ie): void
    {
        $this->assertSame(['checked' => true, 'valid' => true, 'message' => null], StateRegistration::check($uf, $ie));
    }

    #[TestWith(['GO', '109876548'])] // DV errado
    #[TestWith(['GO', '101031050'])] // na faixa especial o DV é 1, não 0
    #[TestWith(['GO', '309876547'])] // prefixo inexistente em GO
    #[TestWith(['GO', '10987654'])] // 8 dígitos
    #[TestWith(['DF', '0730000100108'])] // 2º DV errado
    #[TestWith(['DF', '0830000100109'])] // não começa com 07
    public function test_ie_invalida_gera_aviso_com_a_uf(string $uf, string $ie): void
    {
        $result = StateRegistration::check($uf, $ie);

        $this->assertFalse($result['valid']);
        $this->assertSame("A inscrição estadual não confere com o dígito verificador de {$uf}. Confira o número.", $result['message']);
    }

    public function test_isento_e_uf_sem_algoritmo_nao_sao_conferidos(): void
    {
        $this->assertSame(['checked' => false, 'valid' => true, 'message' => null], StateRegistration::check('GO', 'ISENTO'));
        $this->assertSame(['checked' => false, 'valid' => true, 'message' => null], StateRegistration::check('SP', '110042490114'));
    }

    public function test_ie_com_letras_e_recusada(): void
    {
        $this->assertSame('A inscrição estadual deve ter só números (ou "ISENTO").', StateRegistration::check('GO', '10.987.654-7')['message']);
    }
}
