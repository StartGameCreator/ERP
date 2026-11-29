<?php

/**
 * Códigos que variam por UF na EFD ICMS/IPI (tabelas publicadas por cada SEFAZ). Valor nulo = ainda não conferido:
 * o gerador deixa o campo vazio e aponta erro no relatório, para o contador informar antes de levar ao PVA.
 *
 * - icms_rec: código de receita do ICMS próprio (E116.COD_REC), conforme a tabela da UF.
 * - fcp_rec: código de receita do FCP (E116 com COD_OR 006).
 * - st_rec: código de receita do ICMS-ST recolhido para a UF (E250.COD_REC).
 * - difal_rec: código de receita do DIFAL/FCP do destino (E316.COD_REC).
 * - ciap_adjustment: código de ajuste da apuração (E111.COD_AJ_APUR) para o crédito do CIAP (tabela 5.1.1 da UF).
 */
return [
    'GO' => ['icms_rec' => null, 'fcp_rec' => null, 'st_rec' => null, 'difal_rec' => null, 'ciap_adjustment' => null],
    'DF' => ['icms_rec' => null, 'fcp_rec' => null, 'st_rec' => null, 'difal_rec' => null, 'ciap_adjustment' => null],
];
