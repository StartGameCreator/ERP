<?php

/**
 * Regras-base da PLATAFORMA para Goiás (GO) e Distrito Federal (DF) — Fase 9.2.
 *
 * São o ponto de partida, não a palavra final: TODAS entram como "não conferidas" (validated = false) e cada
 * empresa pode criar exceções próprias (benefícios, produtos com ST, monofásicos…), que vencem estas.
 * Benefícios fiscais, MVA de ST e FCP por produto NÃO são semeados: dependem do produto e do enquadramento
 * da empresa e devem ser cadastrados com o contador.
 *
 * Referências gerais: LC 87/1996; RCTE-GO (Decreto GO 4.852/1997); RICMS-DF (Decreto DF 18.955/1997);
 * Leis 9.718/1998, 10.637/2002 e 10.833/2003 (PIS/COFINS); LC 123/2006 (Simples); LC 214/2025 (CBS/IBS).
 */
$cfops = fn (string $state, string $interstate) => ['state' => $state, 'interstate' => $interstate];

return [
    // ------------------------------------------------------------------ Naturezas de operação
    'operations' => [
        'sale' => [
            'name' => 'Venda de mercadoria', 'direction' => 'out', 'purpose' => 1, 'is_revenue' => true,
            'cfops' => [
                'resale' => $cfops('5102', '6102'), 'production' => $cfops('5101', '6101'),
                'st_substitute_resale' => $cfops('5403', '6403'), 'st_substitute_production' => $cfops('5401', '6401'),
                'st_substituted' => $cfops('5405', '6404'),
                // Interestadual a não contribuinte (EC 87/2015).
                'non_contributor_resale' => $cfops('5102', '6108'), 'non_contributor_production' => $cfops('5101', '6107'),
            ],
        ],
        'sale_return' => [
            'name' => 'Devolução de venda', 'direction' => 'in', 'purpose' => 4, 'is_revenue' => false,
            'cfops' => [
                'resale' => $cfops('1202', '2202'), 'production' => $cfops('1201', '2201'),
                'st_substituted' => $cfops('1411', '2411'), 'st_substitute_resale' => $cfops('1411', '2411'), 'st_substitute_production' => $cfops('1410', '2410'),
            ],
        ],
        'purchase_return' => [
            'name' => 'Devolução de compra', 'direction' => 'out', 'purpose' => 4, 'is_revenue' => false,
            'cfops' => [
                'resale' => $cfops('5202', '6202'), 'production' => $cfops('5201', '6201'),
                'st_substituted' => $cfops('5411', '6411'), 'st_substitute_resale' => $cfops('5411', '6411'), 'st_substitute_production' => $cfops('5410', '6410'),
            ],
        ],
        'transfer' => [
            'name' => 'Transferência entre filiais', 'direction' => 'out', 'purpose' => 1, 'is_revenue' => false,
            'cfops' => [
                'resale' => $cfops('5152', '6152'), 'production' => $cfops('5151', '6151'),
                'st_substituted' => $cfops('5409', '6409'), 'st_substitute_resale' => $cfops('5409', '6409'), 'st_substitute_production' => $cfops('5408', '6408'),
            ],
        ],
        'bonus' => [
            'name' => 'Bonificação, doação ou brinde', 'direction' => 'out', 'purpose' => 1, 'is_revenue' => false,
            'cfops' => ['resale' => $cfops('5910', '6910'), 'production' => $cfops('5910', '6910')],
        ],
        'repair_shipment' => [
            'name' => 'Remessa para conserto ou reparo', 'direction' => 'out', 'purpose' => 1, 'is_revenue' => false,
            'cfops' => ['resale' => $cfops('5915', '6915'), 'production' => $cfops('5915', '6915')],
        ],
        'demo_shipment' => [
            'name' => 'Remessa para demonstração', 'direction' => 'out', 'purpose' => 1, 'is_revenue' => false,
            'cfops' => ['resale' => $cfops('5912', '6912'), 'production' => $cfops('5912', '6912')],
        ],
        'industrialization_shipment' => [
            'name' => 'Remessa para industrialização por encomenda', 'direction' => 'out', 'purpose' => 1, 'is_revenue' => false,
            'cfops' => ['resale' => $cfops('5901', '6901'), 'production' => $cfops('5901', '6901')],
        ],
    ],

    // ------------------------------------------------------------------ ICMS por UF de origem (GO e DF)
    // "rate: auto" = alíquota da tabela oficial (interna modal, interestadual 7/12% ou 4% de importados).
    'icms_by_uf' => [
        ['key' => 'sale', 'name' => 'Venda tributada', 'operation_kind' => 'sale', 'result' => ['cst' => '00', 'csosn' => '102', 'rate' => 'auto'],
            'legal_act' => 'LC 87/1996, arts. 2º e 13; LC 123/2006 (CSOSN 102 = Simples sem permissão de crédito)'],
        ['key' => 'bonus', 'name' => 'Bonificação/brinde tributada', 'operation_kind' => 'bonus', 'result' => ['cst' => '00', 'csosn' => '102', 'rate' => 'auto'],
            'legal_act' => 'LC 87/1996, art. 12, I (saída a qualquer título)'],
        ['key' => 'sale_return', 'name' => 'Devolução de venda (crédito do imposto da saída)', 'operation_kind' => 'sale_return', 'result' => ['cst' => '00', 'csosn' => '900', 'rate' => 'auto'],
            'legal_act' => 'Conferir: o tratamento acompanha a nota de saída devolvida', 'notes' => 'Na emissão (9.4) a alíquota e a base virão da nota referenciada.'],
        ['key' => 'purchase_return', 'name' => 'Devolução de compra (estorno do crédito)', 'operation_kind' => 'purchase_return', 'result' => ['cst' => '00', 'csosn' => '900', 'rate' => 'auto'],
            'legal_act' => 'Conferir: o tratamento acompanha a nota de entrada devolvida', 'notes' => 'Na emissão (9.4) a alíquota e a base virão da nota referenciada.'],
        ['key' => 'transfer_state', 'name' => 'Transferência interna (não incidência)', 'operation_kind' => 'transfer', 'scope' => 'state', 'result' => ['cst' => '41', 'csosn' => '400', 'rate' => '0'],
            'legal_act' => 'STF ADC 49; LC 87/1996, art. 3º, II-A e art. 12, §4º (LC 204/2023)', 'notes' => 'Conferir se a UF prevê opção de equiparação à operação tributada.'],
        ['key' => 'transfer_interstate', 'name' => 'Transferência interestadual (transferência do crédito)', 'operation_kind' => 'transfer', 'scope' => 'interstate', 'result' => ['cst' => '00', 'csosn' => '400', 'rate' => 'auto'],
            'legal_act' => 'LC 87/1996, art. 12, §§4º e 5º (LC 204/2023); Convênio ICMS 178/2023'],
        ['key' => 'repair', 'name' => 'Remessa para conserto (suspensão)', 'operation_kind' => 'repair_shipment', 'result' => ['cst' => '50', 'csosn' => '400', 'rate' => '0'],
            'legal_act' => 'Conferir no RCTE-GO / RICMS-DF (suspensão condicionada ao retorno)'],
        ['key' => 'demo', 'name' => 'Remessa para demonstração (suspensão)', 'operation_kind' => 'demo_shipment', 'result' => ['cst' => '50', 'csosn' => '400', 'rate' => '0'],
            'legal_act' => 'Conferir no RCTE-GO / RICMS-DF (tratamento e prazo de retorno)'],
        ['key' => 'industrialization', 'name' => 'Remessa para industrialização (suspensão)', 'operation_kind' => 'industrialization_shipment', 'result' => ['cst' => '50', 'csosn' => '400', 'rate' => '0'],
            'legal_act' => 'Convênio AE 15/1974; conferir no RCTE-GO / RICMS-DF'],
    ],
    'icms_ufs' => ['GO', 'DF'],

    // ------------------------------------------------------------------ PIS/COFINS (federal: sem UF)
    'pis_cofins' => [
        ['key' => 'sn_all', 'name' => 'Simples Nacional: PIS/COFINS no DAS', 'issuer_regime' => 'simples', 'result' => ['cst' => '49', 'pis_rate' => '0', 'cofins_rate' => '0'],
            'legal_act' => 'LC 123/2006, art. 13'],
        ['key' => 'mei_all', 'name' => 'MEI: PIS/COFINS no DAS', 'issuer_regime' => 'mei', 'result' => ['cst' => '49', 'pis_rate' => '0', 'cofins_rate' => '0'],
            'legal_act' => 'LC 123/2006, art. 18-A'],
        ['key' => 'presumido_other', 'name' => 'Presumido: outras saídas (sem receita)', 'issuer_regime' => 'presumido', 'result' => ['cst' => '49', 'pis_rate' => '0', 'cofins_rate' => '0'],
            'legal_act' => 'Lei 9.718/1998, art. 3º'],
        ['key' => 'presumido_sale', 'name' => 'Presumido: venda (cumulativo 0,65% / 3%)', 'issuer_regime' => 'presumido', 'operation_kind' => 'sale', 'result' => ['cst' => '01', 'pis_rate' => '0.65', 'cofins_rate' => '3.00'],
            'legal_act' => 'Lei 9.718/1998, arts. 2º, 3º e 8º; LC 70/1991'],
        ['key' => 'presumido_sale_return', 'name' => 'Presumido: devolução de venda (dedução da receita)', 'issuer_regime' => 'presumido', 'operation_kind' => 'sale_return', 'result' => ['cst' => '98', 'pis_rate' => '0', 'cofins_rate' => '0'],
            'legal_act' => 'Lei 9.718/1998, art. 3º, §2º, I (vendas canceladas/devolvidas excluídas da base)'],
        ['key' => 'real_other', 'name' => 'Real: outras saídas (sem receita)', 'issuer_regime' => 'real', 'result' => ['cst' => '49', 'pis_rate' => '0', 'cofins_rate' => '0'],
            'legal_act' => 'Leis 10.637/2002 e 10.833/2003, art. 1º'],
        ['key' => 'real_sale', 'name' => 'Real: venda (não cumulativo 1,65% / 7,6%)', 'issuer_regime' => 'real', 'operation_kind' => 'sale', 'result' => ['cst' => '01', 'pis_rate' => '1.65', 'cofins_rate' => '7.60'],
            'legal_act' => 'Lei 10.637/2002, art. 2º; Lei 10.833/2003, art. 2º'],
        ['key' => 'real_sale_return', 'name' => 'Real: devolução de venda (crédito)', 'issuer_regime' => 'real', 'operation_kind' => 'sale_return', 'result' => ['cst' => '50', 'pis_rate' => '1.65', 'cofins_rate' => '7.60'],
            'legal_act' => 'Lei 10.637/2002, art. 3º, VIII; Lei 10.833/2003, art. 3º, VIII (bens devolvidos)'],
    ],

    // ------------------------------------------------------------------ ISS (Fase 9.4C) por município de incidência
    // Alíquota geral do município (LC 116/2003: mínimo 2%, máximo 5%). Alíquotas por item da LC 116, benefícios e a
    // retenção pelo tomador (lei municipal) entram como regras da empresa ou novas regras com item/município.
    // No Simples/MEI o ISS vai no DAS: a alíquota daqui só é usada quando o tomador retém (informe a efetiva do Simples).
    'iss' => [
        ['key' => 'goiania', 'name' => 'ISS Goiânia — alíquota geral', 'municipality' => '5208707', 'result' => ['rate' => '5.00', 'taxation' => '1', 'withholding' => 'never'],
            'legal_act' => 'LC 116/2003, arts. 1º, 3º e 8º; Código Tributário Municipal de Goiânia (alíquotas por item a conferir)'],
        ['key' => 'brasilia', 'name' => 'ISS Distrito Federal — alíquota geral', 'municipality' => '5300108', 'result' => ['rate' => '5.00', 'taxation' => '1', 'withholding' => 'never'],
            'legal_act' => 'LC 116/2003; Lei Complementar DF 4/1994 e Decreto DF 25.508/2005 (RISS) — alíquotas por item a conferir'],
    ],

    // ------------------------------------------------------------------ CBS/IBS — ano-teste 2026
    // Destaque informativo (CBS 0,9% e IBS 0,1%), compensável com PIS/COFINS; só regime normal.
    // As alíquotas de 2027 em diante entram como novas regras com vigência quando forem publicadas.
    'ibs_cbs' => [
        ['key' => '2026_presumido_sale', 'name' => 'CBS/IBS 2026 (teste) — venda', 'issuer_regime' => 'presumido', 'operation_kind' => 'sale'],
        ['key' => '2026_real_sale', 'name' => 'CBS/IBS 2026 (teste) — venda', 'issuer_regime' => 'real', 'operation_kind' => 'sale'],
    ],
    'ibs_cbs_2026' => [
        'result' => ['cst' => '000', 'class_trib' => '000001', 'cbs_rate' => '0.90', 'ibs_uf_rate' => '0.10', 'ibs_mun_rate' => '0.00'],
        'valid_from' => '2026-01-01', 'valid_until' => '2026-12-31',
        'legal_act' => 'LC 214/2025, arts. 343 a 346 (ano-teste 2026)',
    ],
];
