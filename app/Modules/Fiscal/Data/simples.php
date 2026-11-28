<?php

/**
 * Simples Nacional — LC 123/2006, Anexos I a V, com a redação da LC 155/2016 (vigente desde 01/01/2018).
 * Cada faixa: limite superior da RBT12 (centavos), alíquota nominal (%), parcela a deduzir (centavos) e a partilha
 * (% de cada tributo dentro do DAS). A partilha serve para a SEGREGAÇÃO (ex.: receita com ICMS já retido por ST não
 * paga a parcela do ICMS no DAS). Na 6ª faixa (acima do sublimite de R$ 3,6 milhões) ICMS e ISS ficam fora do DAS.
 *
 * Parâmetros legais: conferir com o contador antes de usar em produção (validated = false).
 */
$bracket = fn (int $limitReais, string $rate, int $deductionReais, array $split) => [
    'limit_cents' => $limitReais * 100, 'rate' => $rate, 'deduction_cents' => $deductionReais * 100, 'split' => $split,
];

return [
    'legal_act' => 'LC 123/2006, Anexos I a V (redação da LC 155/2016)',
    'validated' => false,
    'limit_cents' => 4_800_000_00,        // teto do Simples
    'sublimit_cents' => 3_600_000_00,     // sublimite de ICMS/ISS
    'r_factor_threshold' => '0.28',       // fator "r" ≥ 28% → Anexo III; abaixo → Anexo V
    'annexes' => [
        'I' => ['name' => 'Comércio', 'brackets' => [
            $bracket(180_000, '4.00', 0, ['irpj' => '5.50', 'csll' => '3.50', 'cofins' => '12.74', 'pis' => '2.76', 'cpp' => '41.50', 'icms' => '34.00']),
            $bracket(360_000, '7.30', 5_940, ['irpj' => '5.50', 'csll' => '3.50', 'cofins' => '12.74', 'pis' => '2.76', 'cpp' => '41.50', 'icms' => '34.00']),
            $bracket(720_000, '9.50', 13_860, ['irpj' => '5.50', 'csll' => '3.50', 'cofins' => '12.74', 'pis' => '2.76', 'cpp' => '42.00', 'icms' => '33.50']),
            $bracket(1_800_000, '10.70', 22_500, ['irpj' => '5.50', 'csll' => '3.50', 'cofins' => '12.74', 'pis' => '2.76', 'cpp' => '42.00', 'icms' => '33.50']),
            $bracket(3_600_000, '14.30', 87_300, ['irpj' => '5.50', 'csll' => '3.50', 'cofins' => '12.74', 'pis' => '2.76', 'cpp' => '42.00', 'icms' => '33.50']),
            $bracket(4_800_000, '19.00', 378_000, ['irpj' => '13.50', 'csll' => '10.00', 'cofins' => '28.27', 'pis' => '6.13', 'cpp' => '42.10', 'icms' => '0.00']),
        ]],
        'II' => ['name' => 'Indústria', 'brackets' => [
            $bracket(180_000, '4.50', 0, ['irpj' => '5.50', 'csll' => '3.50', 'cofins' => '11.51', 'pis' => '2.49', 'cpp' => '37.50', 'ipi' => '7.50', 'icms' => '32.00']),
            $bracket(360_000, '7.80', 5_940, ['irpj' => '5.50', 'csll' => '3.50', 'cofins' => '11.51', 'pis' => '2.49', 'cpp' => '37.50', 'ipi' => '7.50', 'icms' => '32.00']),
            $bracket(720_000, '10.00', 13_860, ['irpj' => '5.50', 'csll' => '3.50', 'cofins' => '11.51', 'pis' => '2.49', 'cpp' => '37.50', 'ipi' => '7.50', 'icms' => '32.00']),
            $bracket(1_800_000, '11.20', 22_500, ['irpj' => '5.50', 'csll' => '3.50', 'cofins' => '11.51', 'pis' => '2.49', 'cpp' => '37.50', 'ipi' => '7.50', 'icms' => '32.00']),
            $bracket(3_600_000, '14.70', 85_500, ['irpj' => '5.50', 'csll' => '3.50', 'cofins' => '11.51', 'pis' => '2.49', 'cpp' => '37.50', 'ipi' => '7.50', 'icms' => '32.00']),
            $bracket(4_800_000, '30.00', 720_000, ['irpj' => '8.50', 'csll' => '7.50', 'cofins' => '20.96', 'pis' => '4.54', 'cpp' => '23.50', 'ipi' => '35.00', 'icms' => '0.00']),
        ]],
        'III' => ['name' => 'Serviços (fator "r" ≥ 28%)', 'brackets' => [
            $bracket(180_000, '6.00', 0, ['irpj' => '4.00', 'csll' => '3.50', 'cofins' => '12.82', 'pis' => '2.78', 'cpp' => '43.40', 'iss' => '33.50']),
            $bracket(360_000, '11.20', 9_360, ['irpj' => '4.00', 'csll' => '3.50', 'cofins' => '14.05', 'pis' => '3.05', 'cpp' => '43.40', 'iss' => '32.00']),
            $bracket(720_000, '13.50', 17_640, ['irpj' => '4.00', 'csll' => '3.50', 'cofins' => '13.64', 'pis' => '2.96', 'cpp' => '43.40', 'iss' => '32.50']),
            $bracket(1_800_000, '16.00', 35_640, ['irpj' => '4.00', 'csll' => '3.50', 'cofins' => '13.64', 'pis' => '2.96', 'cpp' => '43.40', 'iss' => '32.50']),
            $bracket(3_600_000, '21.00', 125_640, ['irpj' => '4.00', 'csll' => '3.50', 'cofins' => '12.82', 'pis' => '2.78', 'cpp' => '43.40', 'iss' => '33.50']),
            $bracket(4_800_000, '33.00', 648_000, ['irpj' => '35.00', 'csll' => '15.00', 'cofins' => '16.03', 'pis' => '3.47', 'cpp' => '30.50', 'iss' => '0.00']),
        ]],
        'IV' => ['name' => 'Serviços (CPP fora do DAS)', 'brackets' => [
            $bracket(180_000, '4.50', 0, ['irpj' => '18.80', 'csll' => '15.20', 'cofins' => '17.67', 'pis' => '3.83', 'iss' => '44.50']),
            $bracket(360_000, '9.00', 8_100, ['irpj' => '19.80', 'csll' => '15.20', 'cofins' => '20.55', 'pis' => '4.45', 'iss' => '40.00']),
            $bracket(720_000, '10.20', 12_420, ['irpj' => '20.80', 'csll' => '15.20', 'cofins' => '19.73', 'pis' => '4.27', 'iss' => '40.00']),
            $bracket(1_800_000, '14.00', 39_780, ['irpj' => '17.80', 'csll' => '19.20', 'cofins' => '18.90', 'pis' => '4.10', 'iss' => '40.00']),
            $bracket(3_600_000, '22.00', 183_780, ['irpj' => '18.80', 'csll' => '19.20', 'cofins' => '18.08', 'pis' => '3.92', 'iss' => '40.00']),
            $bracket(4_800_000, '33.00', 828_000, ['irpj' => '53.50', 'csll' => '21.50', 'cofins' => '20.55', 'pis' => '4.45', 'iss' => '0.00']),
        ]],
        'V' => ['name' => 'Serviços (fator "r" < 28%)', 'brackets' => [
            $bracket(180_000, '15.50', 0, ['irpj' => '25.00', 'csll' => '15.00', 'cofins' => '14.10', 'pis' => '3.05', 'cpp' => '28.85', 'iss' => '14.00']),
            $bracket(360_000, '18.00', 4_500, ['irpj' => '23.00', 'csll' => '15.00', 'cofins' => '14.10', 'pis' => '3.05', 'cpp' => '27.85', 'iss' => '17.00']),
            $bracket(720_000, '19.50', 9_900, ['irpj' => '24.00', 'csll' => '15.00', 'cofins' => '14.92', 'pis' => '3.23', 'cpp' => '23.85', 'iss' => '19.00']),
            $bracket(1_800_000, '20.50', 17_100, ['irpj' => '21.00', 'csll' => '15.00', 'cofins' => '15.74', 'pis' => '3.41', 'cpp' => '23.85', 'iss' => '21.00']),
            $bracket(3_600_000, '23.00', 62_100, ['irpj' => '23.00', 'csll' => '12.50', 'cofins' => '14.10', 'pis' => '3.05', 'cpp' => '23.85', 'iss' => '23.50']),
            $bracket(4_800_000, '30.50', 540_000, ['irpj' => '35.00', 'csll' => '15.50', 'cofins' => '16.44', 'pis' => '3.56', 'cpp' => '29.50', 'iss' => '0.00']),
        ]],
    ],
    // MEI (LC 123/2006, art. 18-A): DAS fixo = 5% do salário mínimo (INSS) + R$ 1,00 de ICMS (comércio/indústria) + R$ 5,00 de ISS (serviços).
    'mei' => [
        'legal_act' => 'LC 123/2006, art. 18-A, §3º, V',
        'inss_pct' => '5.00',
        'icms_cents' => 100,
        'iss_cents' => 500,
        'annual_limit_cents' => 81_000_00,   // limite anual (proporcional a R$ 6.750,00 por mês no ano de início)
        'monthly_limit_cents' => 6_750_00,
        'tolerance_pct' => '20.00',          // excesso de até 20%: continua MEI, paga DAS complementar; acima: desenquadramento retroativo
    ],
];
