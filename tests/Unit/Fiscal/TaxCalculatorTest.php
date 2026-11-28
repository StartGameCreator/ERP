<?php

namespace Tests\Unit\Fiscal;

use App\Modules\Fiscal\Services\TaxCalculator;
use PHPUnit\Framework\TestCase;

/** Cálculo puro dos tributos de um item (valores conferidos à mão, em centavos). */
class TaxCalculatorTest extends TestCase
{
    private const RULE = ['rule' => ['id' => 'r']];

    private function det(array $parts, array $context = []): array
    {
        return $parts + ['context' => $context + ['regime' => 'real', 'final_consumer' => false, 'recipient_type' => 'contributor']];
    }

    private function icms(string $code, string $rate, array $extra = [], string $type = 'cst'): array
    {
        return ['code_type' => $type, 'code' => $code, 'rate' => $rate] + $extra + self::RULE;
    }

    private function calc(array $det, int $gross = 10000, int $discount = 0, array $extra = []): array
    {
        return (new TaxCalculator)->calculate($det, $extra + ['gross_cents' => $gross, 'discount_cents' => $discount, 'quantity' => '1', 'exclude_icms_from_pis_cofins' => true, 'sn_credit_rate' => null]);
    }

    /** @return array<string, int> */
    private function amounts(array $result): array
    {
        return array_column($result['rows'], 'amount_cents', 'tax');
    }

    private function base(array $result, string $tax): int
    {
        return collect($result['rows'])->firstWhere('tax', $tax)['base_cents'];
    }

    public function test_lucro_real_interna_com_tema_69_e_cbs_ibs_2026(): void
    {
        $result = $this->calc($this->det([
            'icms' => $this->icms('00', '19.0000'),
            'pis_cofins' => ['cst' => '01', 'pis_rate' => '1.65', 'cofins_rate' => '7.60'] + self::RULE,
            'ibs_cbs' => ['cst' => '000', 'class_trib' => '000001', 'cbs_rate' => '0.90', 'ibs_uf_rate' => '0.10', 'ibs_mun_rate' => '0.00'] + self::RULE,
        ]));

        // ICMS 19,00; PIS/COFINS sobre 81,00 → 1,3365 e 6,156; CBS/IBS sobre 100 − 19 − 1,34 − 6,16 = 73,50.
        $this->assertSame(['icms' => 1900, 'pis' => 134, 'cofins' => 616, 'cbs' => 66, 'ibs_uf' => 7, 'ibs_mun' => 0], $this->amounts($result));
        $this->assertSame(8100, $this->base($result, 'pis'));
        $this->assertSame(7350, $this->base($result, 'cbs'));
        $this->assertSame(0, $result['added_cents']);
    }

    public function test_sem_exclusao_do_icms_a_base_de_pis_cofins_e_o_valor_liquido(): void
    {
        $result = $this->calc($this->det(['icms' => $this->icms('00', '19.0000'), 'pis_cofins' => ['cst' => '01', 'pis_rate' => '0.65', 'cofins_rate' => '3.00'] + self::RULE]), extra: ['exclude_icms_from_pis_cofins' => false]);

        $this->assertSame(10000, $this->base($result, 'pis'));
        $this->assertSame(65, $this->amounts($result)['pis']);
    }

    public function test_desconto_reducao_de_base_e_diferimento(): void
    {
        // Líquido 100 − 10 = 90; base 90 × (1 − 33,33%) = 60,00; × 19% = 11,40; diferido 50% = 5,70.
        $result = $this->calc($this->det(['icms' => $this->icms('51', '19.0000', ['base_reduction_pct' => '33.33', 'deferral_pct' => '50'])]), discount: 1000);

        $this->assertSame(6000, $this->base($result, 'icms'));
        $this->assertSame(570, $this->amounts($result)['icms']);
    }

    public function test_icms_st_com_mva_ajustada_deduz_o_icms_proprio_e_soma_ao_total(): void
    {
        // Base ST = 100 × 1,54 = 154,00; × 20% = 30,80 − ICMS próprio 12,00 = 18,80; FCP-ST 2% = 3,08.
        $result = $this->calc($this->det([
            'icms' => $this->icms('10', '12.0000'),
            'icms_st' => ['mva_pct' => '40.0000', 'mva_adjusted_pct' => '54.0000', 'mva_adjusted' => true, 'internal_rate' => '20.0000', 'fcp_st_rate' => '2'] + self::RULE,
        ]));

        $this->assertSame(['icms' => 1200, 'icms_st' => 1880, 'fcp_st' => 308], $this->amounts($result));
        $this->assertSame(15400, $this->base($result, 'icms_st'));
        $this->assertSame(1880 + 308, $result['added_cents']);
    }

    public function test_simples_substituto_deduz_o_icms_proprio_calculado_sem_destaque(): void
    {
        $result = $this->calc($this->det([
            'icms' => $this->icms('202', '12.0000', type: 'csosn'),
            'icms_st' => ['mva_pct' => '54.0000', 'mva_adjusted_pct' => '54.0000', 'internal_rate' => '20.0000'] + self::RULE,
        ], ['regime' => 'simples']));

        $this->assertSame(['icms' => 0, 'icms_st' => 1880], $this->amounts($result));
    }

    public function test_ipi_entra_na_base_do_icms_para_consumidor_final_e_na_base_da_st(): void
    {
        $result = $this->calc($this->det([
            'ipi' => ['cst' => '50', 'rate' => '10'] + self::RULE,
            'icms' => $this->icms('10', '12.0000'),
            'icms_st' => ['mva_pct' => '30', 'internal_rate' => '19.0000'] + self::RULE,
        ], ['final_consumer' => true]));

        // IPI 10,00; ICMS (100 + 10) × 12% = 13,20; ST (100 + 10) × 1,30 = 143,00 × 19% = 27,17 − 13,20 = 13,97.
        $this->assertSame(['ipi' => 1000, 'icms' => 1320, 'icms_st' => 1397], $this->amounts($result));
        $this->assertSame(1000 + 1397, $result['added_cents']);
    }

    public function test_st_por_pauta_multiplica_pela_quantidade(): void
    {
        $result = $this->calc($this->det([
            'icms' => $this->icms('10', '19.0000'),
            'icms_st' => ['pauta_cents' => 500, 'internal_rate' => '19.0000'] + self::RULE,
        ]), gross: 1200, extra: ['quantity' => '3.000']);

        // Base 5,00 × 3 = 15,00 × 19% = 2,85 − ICMS próprio 12,00 × 19% = 2,28 → 0,57.
        $this->assertSame(1500, $this->base($result, 'icms_st'));
        $this->assertSame(57, $this->amounts($result)['icms_st']);
    }

    public function test_difal_base_unica_e_base_dupla(): void
    {
        $difal = ['payer' => 'sender', 'interstate_rate' => '12.0000', 'destination_rate' => '20.0000'];
        $single = $this->calc($this->det(['icms' => $this->icms('00', '12.0000'), 'difal' => $difal], ['recipient_type' => 'non_contributor', 'final_consumer' => true]));
        $double = $this->calc($this->det(['icms' => $this->icms('00', '12.0000', ['difal_base' => 'double', 'destination_fcp_rate' => '2']), 'difal' => $difal]));

        $this->assertSame(800, $this->amounts($single)['difal']);           // 100 × (20% − 12%)
        $this->assertSame(1000, $this->amounts($double)['difal']);          // (100 − 12) ÷ 0,8 = 110 × 20% − 12
        $this->assertSame(11000, $this->base($double, 'difal'));
        $this->assertSame(220, $this->amounts($double)['difal_fcp']);       // 110 × 2%
        $this->assertSame(0, $double['added_cents'], 'DIFAL não soma ao total da nota');
    }

    public function test_credito_do_simples_exige_a_aliquota_do_mes(): void
    {
        $det = $this->det(['icms' => $this->icms('101', '12.0000', type: 'csosn')], ['regime' => 'simples']);

        $this->assertSame(['Informe a alíquota de crédito do Simples Nacional do mês (CSOSN 101).'], $this->calc($det)['errors']);
        $this->assertSame(['icms' => 0, 'icms_sn_credit' => 275], $this->amounts($this->calc($det, extra: ['sn_credit_rate' => '2.75'])));
    }

    public function test_arredonda_meio_para_cima_no_centavo(): void
    {
        // 1,00 × 0,65% = 0,0065 → 0,01; 1,00 × 0,64% = 0,0064 → 0,01 (meio-para-cima só a partir de 0,005).
        $pis = fn (string $rate) => $this->amounts($this->calc($this->det(['pis_cofins' => ['cst' => '01', 'pis_rate' => $rate, 'cofins_rate' => '0'] + self::RULE]), gross: 100))['pis'];

        $this->assertSame(1, $pis('0.65'));
        $this->assertSame(0, $pis('0.40'));
        $this->assertSame(1, $pis('0.50'));
    }
}
