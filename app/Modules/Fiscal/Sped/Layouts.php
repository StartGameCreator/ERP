<?php

namespace App\Modules\Fiscal\Sped;

/**
 * Leiautes dos registros usados (Guia Prático da EFD ICMS/IPI e da EFD-Contribuições). Cada registro = lista dos
 * campos depois de REG, na ordem oficial; "*" marca campo obrigatório checado internamente. O SpedWriter recusa linha
 * com número de campos diferente. Versões do leiaute: conferir a vigente no PVA antes de entregar.
 */
final class Layouts
{
    /** COD_VER da EFD ICMS/IPI por ano do período (Ato COTEPE/ICMS 44/2018 e atualizações) — conferir. */
    public const ICMS_IPI_VERSION = [2024 => '018', 2025 => '019', 2026 => '020'];

    /** COD_VER da EFD-Contribuições (leiaute 1.35+) — conferir. */
    public const CONTRIBUICOES_VERSION = '006';

    private const COMMON = [
        '0001' => ['*IND_MOV'],
        '0100' => ['*NOME', '*CPF', '*CRC', 'CNPJ', 'CEP', 'END', 'NUM', 'COMPL', 'BAIRRO', 'FONE', 'FAX', '*EMAIL', 'COD_MUN'],
        '0150' => ['*COD_PART', '*NOME', '*COD_PAIS', 'CNPJ', 'CPF', 'IE', 'COD_MUN', 'SUFRAMA', 'END', 'NUM', 'COMPL', 'BAIRRO'],
        '0190' => ['*UNID', '*DESCR'],
        'C001' => ['*IND_MOV'], 'D001' => ['*IND_MOV'], '1001' => ['*IND_MOV'], '9001' => ['*IND_MOV'],
        'C100' => ['*IND_OPER', '*IND_EMIT', 'COD_PART', '*COD_MOD', '*COD_SIT', 'SER', '*NUM_DOC', 'CHV_NFE', 'DT_DOC', 'DT_E_S', 'VL_DOC', 'IND_PGTO', 'VL_DESC', 'VL_ABAT_NT',
            'VL_MERC', 'IND_FRT', 'VL_FRT', 'VL_SEG', 'VL_OUT_DA', 'VL_BC_ICMS', 'VL_ICMS', 'VL_BC_ICMS_ST', 'VL_ICMS_ST', 'VL_IPI', 'VL_PIS', 'VL_COFINS', 'VL_PIS_ST', 'VL_COFINS_ST'],
        '9900' => ['*REG_BLC', '*QTD_REG_BLC'],
        '9990' => ['*QTD_LIN_9'],
        '9999' => ['*QTD_LIN'],
    ];

    private const ICMS_IPI = [
        '0000' => ['*COD_VER', '*COD_FIN', '*DT_INI', '*DT_FIN', '*NOME', 'CNPJ', 'CPF', '*UF', '*IE', '*COD_MUN', 'IM', 'SUFRAMA', '*IND_PERFIL', '*IND_ATIV'],
        '0005' => ['*FANTASIA', '*CEP', '*END', 'NUM', 'COMPL', '*BAIRRO', 'FONE', 'FAX', 'EMAIL'],
        '0200' => ['*COD_ITEM', '*DESCR_ITEM', 'COD_BARRA', 'COD_ANT_ITEM', 'UNID_INV', '*TIPO_ITEM', 'COD_NCM', 'EX_IPI', 'COD_GEN', 'COD_LST', 'ALIQ_ICMS', 'CEST'],
        'C101' => ['*VL_FCP_UF_DEST', '*VL_ICMS_UF_DEST', '*VL_ICMS_UF_REM'],
        'C170' => ['*NUM_ITEM', '*COD_ITEM', 'DESCR_COMPL', '*QTD', '*UNID', '*VL_ITEM', 'VL_DESC', '*IND_MOV', '*CST_ICMS', '*CFOP', 'COD_NAT', 'VL_BC_ICMS', 'ALIQ_ICMS', 'VL_ICMS',
            'VL_BC_ICMS_ST', 'ALIQ_ST', 'VL_ICMS_ST', 'IND_APUR', 'CST_IPI', 'COD_ENQ', 'VL_BC_IPI', 'ALIQ_IPI', 'VL_IPI', 'CST_PIS', 'VL_BC_PIS', 'ALIQ_PIS', 'QUANT_BC_PIS', 'ALIQ_PIS_QUANT',
            'VL_PIS', 'CST_COFINS', 'VL_BC_COFINS', 'ALIQ_COFINS', 'QUANT_BC_COFINS', 'ALIQ_COFINS_QUANT', 'VL_COFINS', 'COD_CTA', 'VL_ABAT_NT'],
        'C190' => ['*CST_ICMS', '*CFOP', 'ALIQ_ICMS', '*VL_OPR', '*VL_BC_ICMS', '*VL_ICMS', '*VL_BC_ICMS_ST', '*VL_ICMS_ST', '*VL_RED_BC', '*VL_IPI', 'COD_OBS'],
        'B001' => ['*IND_MOV'], 'E001' => ['*IND_MOV'], 'G001' => ['*IND_MOV'], 'H001' => ['*IND_MOV'], 'K001' => ['*IND_MOV'],
        'E100' => ['*DT_INI', '*DT_FIN'],
        'E110' => ['*VL_TOT_DEBITOS', '*VL_AJ_DEBITOS', '*VL_TOT_AJ_DEBITOS', '*VL_ESTORNOS_CRED', '*VL_TOT_CREDITOS', '*VL_AJ_CREDITOS', '*VL_TOT_AJ_CREDITOS', '*VL_ESTORNOS_DEB',
            '*VL_SLD_CREDOR_ANT', '*VL_SLD_APURADO', '*VL_TOT_DED', '*VL_ICMS_RECOLHER', '*VL_SLD_CREDOR_TRANSPORTAR', '*DEB_ESP'],
        'E111' => ['*COD_AJ_APUR', 'DESCR_COMPL_AJ', '*VL_AJ_APUR'],
        'E116' => ['*COD_OR', '*VL_OR', '*DT_VCTO', '*COD_REC', 'NUM_PROC', 'IND_PROC', 'PROC', 'TXT_COMPL', '*MES_REF'],
        'E200' => ['*UF', '*DT_INI', '*DT_FIN'],
        'E210' => ['*IND_MOV_ST', '*VL_SLD_CRED_ANT_ST', '*VL_DEVOL_ST', '*VL_RESSARC_ST', '*VL_OUT_CRED_ST', '*VL_AJ_CREDITOS_ST', '*VL_RETENCAO_ST', '*VL_OUT_DEB_ST', '*VL_AJ_DEBITOS_ST',
            '*VL_SLD_DEV_ANT_ST', '*VL_DEDUCOES_ST', '*VL_ICMS_RECOL_ST', '*VL_SLD_CRED_ST_TRANSPORTAR', '*DEB_ESP_ST'],
        'E250' => ['*COD_OR', '*VL_OR', '*DT_VCTO', '*COD_REC', 'NUM_PROC', 'IND_PROC', 'PROC', 'TXT_COMPL', '*MES_REF'],
        'E300' => ['*UF', '*DT_INI', '*DT_FIN'],
        'E310' => ['*IND_MOV_FCP_DIFAL', '*VL_SLD_CRED_ANT_DIFAL', '*VL_TOT_DEBITOS_DIFAL', '*VL_OUT_DEB_DIFAL', '*VL_TOT_CREDITOS_DIFAL', '*VL_OUT_CRED_DIFAL', '*VL_SLD_DEV_ANT_DIFAL',
            '*VL_DEDUCOES_DIFAL', '*VL_RECOL_DIFAL', '*VL_SLD_CRED_TRANSPORTAR_DIFAL', '*DEB_ESP_DIFAL', '*VL_SLD_CRED_ANT_FCP', '*VL_TOT_DEB_FCP', '*VL_OUT_DEB_FCP', '*VL_TOT_CRED_FCP',
            '*VL_OUT_CRED_FCP', '*VL_SLD_DEV_ANT_FCP', '*VL_DEDUCOES_FCP', '*VL_RECOL_FCP', '*VL_SLD_CRED_TRANSPORTAR_FCP', '*DEB_ESP_FCP'],
        'E316' => ['*COD_OR', '*VL_OR', '*DT_VCTO', '*COD_REC', 'NUM_PROC', 'IND_PROC', 'PROC', 'TXT_COMPL', '*MES_REF'],
        'E500' => ['*IND_APUR', '*DT_INI', '*DT_FIN'],
        'E510' => ['*CFOP', '*CST_IPI', '*VL_CONT_IPI', '*VL_BC_IPI', '*VL_IPI'],
        'E520' => ['*VL_SD_ANT_IPI', '*VL_DEB_IPI', '*VL_CRED_IPI', '*VL_OD_IPI', '*VL_OC_IPI', '*VL_SC_IPI', '*VL_SD_IPI'],
        'H005' => ['*DT_INV', '*VL_INV', '*MOT_INV'],
        'H010' => ['*COD_ITEM', '*UNID', '*QTD', '*VL_UNIT', '*VL_ITEM', '*IND_PROP', 'COD_PART', 'TXT_COMPL', 'COD_CTA', 'VL_ITEM_IR'],
        '1010' => ['*IND_EXP', '*IND_CCRF', '*IND_COMB', '*IND_USINA', '*IND_VA', '*IND_EE', '*IND_CART', '*IND_FORM', '*IND_AER', '*IND_GIAF1', '*IND_GIAF3', '*IND_GIAF4', '*IND_REST_RESSARC_COMPL_ICMS'],
    ];

    private const CONTRIBUICOES = [
        '0000' => ['*COD_VER', '*TIPO_ESCRIT', 'IND_SIT_ESP', 'NUM_REC_ANTERIOR', '*DT_INI', '*DT_FIN', '*NOME', '*CNPJ', '*UF', '*COD_MUN', 'SUFRAMA', '*IND_NAT_PJ', '*IND_ATIV'],
        '0200' => ['*COD_ITEM', '*DESCR_ITEM', 'COD_BARRA', 'COD_ANT_ITEM', 'UNID_INV', '*TIPO_ITEM', 'COD_NCM', 'EX_IPI', 'COD_GEN', 'COD_LST', 'ALIQ_ICMS'],
        '0110' => ['*COD_INC_TRIB', 'IND_APRO_CRED', 'COD_TIPO_CONT', 'IND_REG_CUM'],
        '0140' => ['COD_EST', '*NOME', '*CNPJ', '*UF', 'IE', '*COD_MUN', 'IM', 'SUFRAMA'],
        'A001' => ['*IND_MOV'], 'F001' => ['*IND_MOV'], 'I001' => ['*IND_MOV'], 'M001' => ['*IND_MOV'], 'P001' => ['*IND_MOV'],
        'C010' => ['*CNPJ', '*IND_ESCRI'],
        'C170' => ['*NUM_ITEM', '*COD_ITEM', 'DESCR_COMPL', 'QTD', 'UNID', '*VL_ITEM', 'VL_DESC', 'IND_MOV', 'CST_ICMS', '*CFOP', 'COD_NAT', 'VL_BC_ICMS', 'ALIQ_ICMS', 'VL_ICMS',
            'VL_BC_ICMS_ST', 'ALIQ_ST', 'VL_ICMS_ST', 'IND_APUR', 'CST_IPI', 'COD_ENQ', 'VL_BC_IPI', 'ALIQ_IPI', 'VL_IPI', '*CST_PIS', 'VL_BC_PIS', 'ALIQ_PIS', 'QUANT_BC_PIS', 'ALIQ_PIS_QUANT',
            'VL_PIS', '*CST_COFINS', 'VL_BC_COFINS', 'ALIQ_COFINS', 'QUANT_BC_COFINS', 'ALIQ_COFINS_QUANT', 'VL_COFINS', 'COD_CTA'],
        'C175' => ['*CFOP', '*VL_OPR', 'VL_DESC', '*CST_PIS', 'VL_BC_PIS', 'ALIQ_PIS', 'QUANT_BC_PIS', 'ALIQ_PIS_QUANT', 'VL_PIS', '*CST_COFINS', 'VL_BC_COFINS', 'ALIQ_COFINS',
            'QUANT_BC_COFINS', 'ALIQ_COFINS_QUANT', 'VL_COFINS', 'COD_CTA', 'INFO_COMPL'],
        'M100' => ['*COD_CRED', '*IND_CRED_ORI', 'VL_BC_PIS', 'ALIQ_PIS', 'QUANT_BC_PIS', 'ALIQ_PIS_QUANT', '*VL_CRED', '*VL_AJUS_ACRES', '*VL_AJUS_REDUC', '*VL_CRED_DIF', '*VL_CRED_DISP',
            '*IND_DESC_CRED', 'VL_CRED_DESC', '*SLD_CRED'],
        'M105' => ['*NAT_BC_CRED', '*CST_PIS', 'VL_BC_PIS_TOT', 'VL_BC_PIS_CUM', 'VL_BC_PIS_NC', 'VL_BC_PIS', 'QUANT_BC_PIS_TOT', 'QUANT_BC_PIS', 'DESC_CRED'],
        'M200' => ['*VL_TOT_CONT_NC_PER', '*VL_TOT_CRED_DESC', '*VL_TOT_CRED_DESC_ANT', '*VL_TOT_CONT_NC_DEV', '*VL_RET_NC', '*VL_OUT_DED_NC', '*VL_CONT_NC_REC', '*VL_TOT_CONT_CUM_PER',
            '*VL_RET_CUM', '*VL_OUT_DED_CUM', '*VL_CONT_CUM_REC', '*VL_TOT_CONT_REC'],
        'M205' => ['*NUM_CAMPO', '*COD_REC', '*VL_DEBITO'],
        'M210' => ['*COD_CONT', '*VL_REC_BRT', '*VL_BC_CONT', '*VL_AJUS_ACRES_BC_PIS', '*VL_AJUS_REDUC_BC_PIS', '*VL_BC_CONT_AJUS', 'ALIQ_PIS', 'QUANT_BC_PIS', 'ALIQ_PIS_QUANT', '*VL_CONT_APUR',
            '*VL_AJUS_ACRES', '*VL_AJUS_REDUC', 'VL_CONT_DIFER', 'VL_CONT_DIFER_ANT', '*VL_CONT_PER'],
        'M400' => ['*CST_PIS', '*VL_TOT_REC', 'COD_CTA', 'DESC_COMPL'],
        'M410' => ['*NAT_REC', '*VL_REC', 'COD_CTA', 'DESC_COMPL'],
        'M500' => ['*COD_CRED', '*IND_CRED_ORI', 'VL_BC_COFINS', 'ALIQ_COFINS', 'QUANT_BC_COFINS', 'ALIQ_COFINS_QUANT', '*VL_CRED', '*VL_AJUS_ACRES', '*VL_AJUS_REDUC', '*VL_CRED_DIFER',
            '*VL_CRED_DISP', '*IND_DESC_CRED', 'VL_CRED_DESC', '*SLD_CRED'],
        'M505' => ['*NAT_BC_CRED', '*CST_COFINS', 'VL_BC_COFINS_TOT', 'VL_BC_COFINS_CUM', 'VL_BC_COFINS_NC', 'VL_BC_COFINS', 'QUANT_BC_COFINS_TOT', 'QUANT_BC_COFINS', 'DESC_CRED'],
        'M600' => ['*VL_TOT_CONT_NC_PER', '*VL_TOT_CRED_DESC', '*VL_TOT_CRED_DESC_ANT', '*VL_TOT_CONT_NC_DEV', '*VL_RET_NC', '*VL_OUT_DED_NC', '*VL_CONT_NC_REC', '*VL_TOT_CONT_CUM_PER',
            '*VL_RET_CUM', '*VL_OUT_DED_CUM', '*VL_CONT_CUM_REC', '*VL_TOT_CONT_REC'],
        'M605' => ['*NUM_CAMPO', '*COD_REC', '*VL_DEBITO'],
        'M610' => ['*COD_CONT', '*VL_REC_BRT', '*VL_BC_CONT', '*VL_AJUS_ACRES_BC_COFINS', '*VL_AJUS_REDUC_BC_COFINS', '*VL_BC_CONT_AJUS', 'ALIQ_COFINS', 'QUANT_BC_COFINS', 'ALIQ_COFINS_QUANT',
            '*VL_CONT_APUR', '*VL_AJUS_ACRES', '*VL_AJUS_REDUC', 'VL_CONT_DIFER', 'VL_CONT_DIFER_ANT', '*VL_CONT_PER'],
        'M800' => ['*CST_COFINS', '*VL_TOT_REC', 'COD_CTA', 'DESC_COMPL'],
        'M810' => ['*NAT_REC', '*VL_REC', 'COD_CTA', 'DESC_COMPL'],
    ];

    /** @return array<string, list<string>> */
    public static function for(string $kind): array
    {
        $closers = [];
        foreach (['0', 'A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'K', 'M', 'P', '1'] as $block) {
            $closers["{$block}990"] = ["*QTD_LIN_{$block}"];
        }

        return ($kind === 'icms_ipi' ? self::ICMS_IPI : self::CONTRIBUICOES) + self::COMMON + $closers;
    }
}
