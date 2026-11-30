<?php

namespace Tests\Unit\Fiscal;

use App\Modules\Fiscal\Support\InboundCredits;
use PHPUnit\Framework\TestCase;

/** Créditos da entrada e custo líquido por regime e uso do item (centavos, conferidos à mão). */
class InboundCreditsTest extends TestCase
{
    /** R$ 1.000,00 de produtos, frete 50,00, ICMS 18% (180,00 sobre 1.000), IPI 10% (100,00), PIS/COFINS do fornecedor CST 01. */
    private function item(array $taxes = []): array
    {
        return ['gross_cents' => 100000, 'discount_cents' => 0, 'freight_cents' => 5000, 'insurance_cents' => 0, 'other_cents' => 0,
            'taxes' => $taxes + ['icms' => ['cst' => '00', 'amount_cents' => 18000], 'ipi' => ['cst' => '50', 'amount_cents' => 10000], 'pis' => ['cst' => '01']]];
    }

    public function test_lucro_real_revenda_credita_icms_e_pis_cofins_sem_o_icms_na_base(): void
    {
        $r = InboundCredits::compute($this->item(), 'real', '00');

        // Base PIS/COFINS = 1.000 + 50 + IPI 100 (não recuperável na revenda) − ICMS 180 = 970,00.
        $this->assertSame(['icms' => 18000, 'ipi' => 0, 'pis' => 1601, 'cofins' => 7372, 'pis_cofins_base' => 97000, 'nature' => '01'],
            array_intersect_key($r['credits'], array_flip(['icms', 'ipi', 'pis', 'cofins', 'pis_cofins_base', 'nature'])));
        // Custo = 1.000 + 50 + 100 − 180 − 16,01 − 73,72 = 880,27.
        $this->assertSame(88027, $r['cost_cents']);
    }

    public function test_lucro_real_insumo_industrial_tambem_credita_ipi(): void
    {
        $r = InboundCredits::compute($this->item(), 'real', '01');

        // Base PIS/COFINS = 1.000 + 50 − 180 = 870,00 (IPI recuperado fica fora).
        $this->assertSame([10000, 87000, '02'], [$r['credits']['ipi'], $r['credits']['pis_cofins_base'], $r['credits']['nature']]);
        $this->assertSame(105000 + 10000 - 18000 - 10000 - 1436 - 6612, $r['cost_cents']);
    }

    public function test_presumido_credita_icms_mas_nao_pis_cofins(): void
    {
        $r = InboundCredits::compute($this->item(), 'presumido', '00');

        $this->assertSame([18000, 0, 0], [$r['credits']['icms'], $r['credits']['pis'], $r['credits']['cofins']]);
        $this->assertSame(105000 + 10000 - 18000, $r['cost_cents']);
    }

    public function test_simples_nao_credita_nada_e_st_vira_custo(): void
    {
        $r = InboundCredits::compute($this->item(['icms' => ['cst' => '10', 'amount_cents' => 18000, 'st_amount_cents' => 4000, 'fcp_st_cents' => 500]]), 'simples', '00');

        $this->assertSame(0, $r['credits']['icms'] + $r['credits']['pis'] + $r['credits']['cofins']);
        $this->assertSame(105000 + 10000 + 4500, $r['cost_cents']);
    }

    public function test_uso_e_consumo_sem_credito_e_imobilizado_vai_para_o_ciap(): void
    {
        $consumo = InboundCredits::compute($this->item(), 'real', '07');
        $ativo = InboundCredits::compute($this->item(), 'real', '08');

        $this->assertSame([0, 0, 115000], [$consumo['credits']['icms'], $consumo['credits']['pis'], $consumo['cost_cents']]);
        $this->assertSame([0, 18000], [$ativo['credits']['icms'], $ativo['credits']['icms_ciap']]);
    }

    public function test_monofasico_e_credito_do_simples_do_fornecedor(): void
    {
        $mono = InboundCredits::compute($this->item(['pis' => ['cst' => '04']]), 'real', '00');
        $fromSimples = InboundCredits::compute($this->item(['icms' => ['csosn' => '101', 'sn_credit_cents' => 1250]]), 'real', '00');

        $this->assertSame([0, 0], [$mono['credits']['pis'], $mono['credits']['cofins']]);
        $this->assertSame(1250, $fromSimples['credits']['icms']);
    }
}
