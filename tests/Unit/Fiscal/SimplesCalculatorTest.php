<?php

namespace Tests\Unit\Fiscal;

use App\Modules\Fiscal\Support\MeiCalculator;
use App\Modules\Fiscal\Support\SimplesCalculator;
use Tests\TestCase;

/** DAS do Simples (faixas, alíquota efetiva, segregação de ST, fator "r", limites) e DAS-MEI. */
class SimplesCalculatorTest extends TestCase
{
    public function test_aliquota_efetiva_pela_faixa_da_rbt12(): void
    {
        // RBT12 R$ 500.000 → 3ª faixa do Anexo I: (500.000 × 9,5% − 13.860) ÷ 500.000 = 6,728%.
        $r = (new SimplesCalculator)->compute(500_000_00, [['annex' => 'I', 'cents' => 50_000_00]]);

        $this->assertSame([3, '6.728000', 3_364_00], [$r['annexes'][0]['bracket'], $r['annexes'][0]['effective_rate'], $r['das_cents']]);
    }

    public function test_receita_com_st_ja_retido_nao_paga_a_parcela_do_icms(): void
    {
        // R$ 40.000 normal × 6,728% = 2.691,20; R$ 10.000 com ST × 6,728% × (1 − 33,5%) = 447,41.
        $r = (new SimplesCalculator)->compute(500_000_00, [['annex' => 'I', 'cents' => 50_000_00, 'st_substituted_cents' => 10_000_00]]);

        $this->assertSame(2_691_20 + 447_41, $r['das_cents']);
    }

    public function test_sem_receita_anterior_vale_a_nominal_da_primeira_faixa(): void
    {
        $r = (new SimplesCalculator)->compute(0, [['annex' => 'II', 'cents' => 10_000_00]]);

        $this->assertSame(['4.500000', 450_00], [$r['annexes'][0]['effective_rate'], $r['das_cents']]);
    }

    public function test_fator_r_decide_entre_anexo_iii_e_v(): void
    {
        $calc = new SimplesCalculator;

        $this->assertSame('III', $calc->serviceAnnex(['III', 'V'], 30_000_00, 100_000_00)['annex']); // 30%
        $this->assertSame('V', $calc->serviceAnnex(['III', 'V'], 27_000_00, 100_000_00)['annex']);   // 27%
        $this->assertSame('IV', $calc->serviceAnnex(['IV'], 0, 100_000_00)['annex']);
    }

    public function test_avisos_de_sublimite_e_de_teto(): void
    {
        $calc = new SimplesCalculator;

        $this->assertStringContainsString('sublimite', $calc->compute(4_000_000_00, [['annex' => 'I', 'cents' => 1_00]])['warnings'][0]);
        $this->assertStringContainsString('excluída do Simples', $calc->compute(5_000_000_00, [['annex' => 'I', 'cents' => 1_00]])['warnings'][0]);
    }

    public function test_das_mei_e_limite_anual(): void
    {
        // 2025: salário mínimo R$ 1.518,00 → INSS 75,90 + ICMS 1,00 = 76,90 (comércio); + ISS 5,00 com serviços.
        $this->assertSame(76_90, MeiCalculator::compute(1_518_00, ['goods' => true, 'services' => false], 0, 12)['das_cents']);
        $this->assertSame(81_90, MeiCalculator::compute(1_518_00, ['goods' => true, 'services' => true], 0, 12)['das_cents']);

        $this->assertSame('warning', MeiCalculator::compute(1_518_00, ['goods' => true, 'services' => false], 70_000_00, 12)['limit_status']);
        $this->assertSame('exceeded_up_to_20', MeiCalculator::compute(1_518_00, ['goods' => true, 'services' => false], 90_000_00, 12)['limit_status']);
        // Ano de início com 6 meses: limite 6 × 6.750 = 40.500; 50.000 passa de 20%.
        $this->assertSame('exceeded_over_20', MeiCalculator::compute(1_518_00, ['goods' => true, 'services' => false], 50_000_00, 6)['limit_status']);
    }
}
