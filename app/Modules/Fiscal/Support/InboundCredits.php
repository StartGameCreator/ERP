<?php

namespace App\Modules\Fiscal\Support;

/**
 * Créditos de uma entrada e o custo líquido do item para o estoque. Cálculo puro (sem banco), em centavos.
 *
 * Quem credita o quê depende do REGIME da empresa e do USO do item (tipo SPED do produto):
 *   00 revenda · 01 matéria-prima · 02 embalagem · 06 intermediário · 10 outros insumos → créditos normais;
 *   07 uso e consumo → sem crédito; 08 ativo imobilizado → ICMS vai para o CIAP (1/48 por mês, na 9.6), não no custo.
 *
 * - Simples/MEI: nenhum crédito (o custo é tudo o que foi pago).
 * - ICMS (Presumido e Real): o destacado na nota; de fornecedor do Simples, o crédito informado (pCredSN/vCredICMSSN).
 * - IPI (Presumido e Real): só para insumo industrial (01, 02, 06, 10); na revenda o IPI vira custo.
 * - PIS/COFINS (só Real, não cumulativo): 1,65% e 7,6% sobre o valor da aquisição SEM o ICMS (Lei 14.592/2023) e sem ST,
 *   salvo produto monofásico/alíquota zero/isento na entrada (CST 04 a 09 do fornecedor). Natureza da base:
 *   01 bens para revenda, 02 bens utilizados como insumo (EFD-Contribuições).
 * - CBS/IBS: o destacado fica registrado como crédito; em 2026 (ano-teste) não altera o custo.
 * Custo = produtos − desconto + frete + seguro + outras + IPI + ST + FCP-ST − créditos de ICMS, IPI, PIS e COFINS.
 */
final class InboundCredits
{
    private const CREDIT_TYPES = ['00', '01', '02', '06', '10'];

    private const INDUSTRIAL_INPUTS = ['01', '02', '06', '10'];

    private const NO_PIS_COFINS_CREDIT_CST = ['04', '05', '06', '07', '08', '09'];

    /**
     * @param  array<string, mixed>  $item  valores do item (centavos) e 'taxes' como no NFeXmlParser
     * @return array{credits: array<string, mixed>, cost_cents: int}
     */
    public static function compute(array $item, string $regime, ?string $itemType): array
    {
        $type = $itemType ?? '00';
        $t = $item['taxes'] ?? [];
        $value = $item['gross_cents'] - $item['discount_cents'] + $item['freight_cents'] + $item['insurance_cents'] + $item['other_cents'];
        $ipiPaid = (int) ($t['ipi']['amount_cents'] ?? 0);
        $st = (int) ($t['icms']['st_amount_cents'] ?? 0) + (int) ($t['icms']['fcp_st_cents'] ?? 0);
        $icmsDestacado = (int) ($t['icms']['amount_cents'] ?? 0) ?: (int) ($t['icms']['sn_credit_cents'] ?? 0);
        $normal = in_array($regime, ['presumido', 'real'], true);

        $credits = ['icms' => 0, 'ipi' => 0, 'pis' => 0, 'cofins' => 0, 'icms_ciap' => 0, 'cbs' => 0, 'ibs' => 0, 'pis_cofins_base' => 0, 'nature' => null, 'item_type' => $type];
        if ($normal) {
            if ($type === '08') {
                $credits['icms_ciap'] = $icmsDestacado;
            } elseif (in_array($type, self::CREDIT_TYPES, true)) {
                $credits['icms'] = $icmsDestacado;
            }
            if (in_array($type, self::INDUSTRIAL_INPUTS, true)) {
                $credits['ipi'] = $ipiPaid;
            }
            $credits['cbs'] = (int) ($t['ibs_cbs']['cbs_cents'] ?? 0);
            $credits['ibs'] = (int) ($t['ibs_cbs']['ibs_uf_cents'] ?? 0) + (int) ($t['ibs_cbs']['ibs_mun_cents'] ?? 0);
        }
        $supplierPisCst = $t['pis']['cst'] ?? null;
        if ($regime === 'real' && in_array($type, self::CREDIT_TYPES, true) && ! in_array($supplierPisCst, self::NO_PIS_COFINS_CREDIT_CST, true)) {
            // Base: valor da aquisição + IPI não recuperável, sem o ICMS destacado (Lei 14.592/2023) e sem o ICMS-ST
            // (leitura conservadora; tema discutido no STJ — conferir com o contador).
            $base = max(0, $value + ($ipiPaid - $credits['ipi']) - (int) ($t['icms']['amount_cents'] ?? 0));
            $credits['pis_cofins_base'] = $base;
            $credits['pis'] = self::pct($base, '1.65');
            $credits['cofins'] = self::pct($base, '7.60');
            $credits['nature'] = $type === '00' ? '01' : '02';
        }

        $cost = $value + $ipiPaid + $st - $credits['icms'] - $credits['ipi'] - $credits['pis'] - $credits['cofins'];

        return ['credits' => $credits, 'cost_cents' => max(0, $cost)];
    }

    private static function pct(int $cents, string $rate): int
    {
        return (int) bcadd(bcdiv(bcmul((string) $cents, $rate, 6), '100', 6), '0.5', 0);
    }
}
