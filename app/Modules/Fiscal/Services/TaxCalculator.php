<?php

namespace App\Modules\Fiscal\Services;

/**
 * Calcula os valores dos tributos de UM item a partir da tributação determinada (TaxDetermination) e dos valores
 * do item. Cálculo puro: sem banco, mesma entrada → mesmo resultado. Centavos inteiros; cada valor é arredondado
 * meio-para-cima no centavo, item a item (regra de validação da NF-e: o total da nota é a soma dos itens).
 *
 * Ordem (cada passo usa o anterior):
 *  1. Valor líquido  L = valor dos produtos − descontos (do item + rateio do desconto do documento).
 *  2. IPI           = L × alíquota.
 *  3. ICMS próprio  base = L (+ IPI quando o destinatário é consumidor final — LC 87/1996, art. 13, §2º),
 *                   menos a redução de base; ICMS = base × alíquota − parcela diferida. FCP sobre a mesma base.
 *     Simples (CSOSN 101/201): crédito ao adquirente = L × alíquota de crédito do mês (LC 123/2006, art. 23).
 *  4. ICMS-ST       base = (L + IPI) × (1 + MVA ajustada) − redução, ou pauta × quantidade;
 *                   ST = base ST × alíquota interna do destino − ICMS próprio. FCP-ST sobre a base ST.
 *  5. DIFAL         base única (não contribuinte) ou base dupla (contribuinte), conforme a regra.
 *  6. PIS/COFINS    base = L − ICMS destacado (Tema 69 do STF), se a empresa usar a exclusão.
 *  7. CBS/IBS       base = L − ICMS − PIS − COFINS (transição; a conferir com o contador).
 * Somam ao total do documento: ST, FCP-ST e IPI. ICMS próprio já está no preço; DIFAL e CBS/IBS (2026) não somam.
 */
class TaxCalculator
{
    private const TAXED_CST = ['00', '10', '20', '51', '70', '90'];

    private const TAXED_CSOSN = ['900'];

    private const IPI_TAXED = ['00', '50'];

    /** @var list<array<string, mixed>> */
    private array $rows = [];

    /** @var list<string> */
    private array $memory = [];

    /** @var list<string> */
    private array $errors = [];

    /**
     * @param  array<string, mixed>  $determination  saída do TaxDetermination (sem erros)
     * @param  array{gross_cents: int, discount_cents: int, quantity: string, exclude_icms_from_pis_cofins: bool, sn_credit_rate: ?string}  $item
     * @return array{rows: list<array<string, mixed>>, added_cents: int, memory: list<string>, errors: list<string>}
     */
    public function calculate(array $determination, array $item): array
    {
        $this->rows = $this->memory = $this->errors = [];
        $context = $determination['context'];
        $net = max(0, $item['gross_cents'] - $item['discount_cents']);
        $this->memory[] = 'Valor líquido = '.$this->money($item['gross_cents']).' − '.$this->money($item['discount_cents']).' = '.$this->money($net);
        if (($context['item_nature'] ?? null) === 'service') {
            return $this->service($determination, $net);
        }

        $ipi = $this->ipi($determination['ipi'] ?? null, $net);
        [$icmsAmount, $icmsBase, $ownForSt] = $this->icms($determination['icms'] ?? null, $context, $net, $ipi, $item['sn_credit_rate']);
        [$st, $fcpSt] = $this->icmsSt($determination['icms_st'] ?? null, $net, $ipi, $item['quantity'], $ownForSt);
        $this->difal($determination['difal'] ?? null, $determination['icms'] ?? null, $icmsBase, $context);
        $regular = in_array($context['regime'], ['presumido', 'real'], true);
        [$pis, $cofins] = $this->pisCofins($determination['pis_cofins'] ?? null, $net, $regular && $item['exclude_icms_from_pis_cofins'] ? $icmsAmount : 0);
        $this->ibsCbs($determination['ibs_cbs'] ?? null, $net - $icmsAmount - $pis - $cofins);

        $added = $st + $fcpSt + $ipi;
        if ($added > 0) {
            $this->memory[] = 'Somado ao total (ST + FCP-ST + IPI) = '.$this->money($added);
        }

        return ['rows' => $this->rows, 'added_cents' => $added, 'withheld_cents' => 0, 'memory' => $this->memory, 'errors' => $this->errors];
    }

    /**
     * Serviço: ISS = base × alíquota (base = valor líquido − redução); no Simples/MEI o ISS vai no DAS (sem destaque),
     * salvo quando o tomador retém. Retenções federais sobre o valor do serviço, dispensadas quando o valor retido for
     * de até R$ 10,00 (Lei 10.833/2003, art. 31, §3º; Lei 9.430/1996, art. 67; INSS: valor mínimo de recolhimento).
     * Nada soma ao total; o que é retido (ISS retido + federais) sai do valor a receber.
     *
     * @param  array<string, mixed>  $determination
     * @return array{rows: list<array<string, mixed>>, added_cents: int, withheld_cents: int, memory: list<string>, errors: list<string>}
     */
    private function service(array $determination, int $net): array
    {
        $context = $determination['context'];
        $withheld = 0;
        $iss = $determination['iss'] ?? null;
        $issAmount = 0;
        if ($iss !== null) {
            $base = isset($iss['base_reduction_pct']) ? $this->reduce($net, (string) $iss['base_reduction_pct']) : $net;
            $taxable = $iss['taxation'] === '1';
            $owed = $taxable && (! $iss['in_das'] || $iss['withheld']);
            $issAmount = $owed ? $this->pct($base, (string) $iss['rate']) : 0;
            $this->row('iss', $iss['taxation'], $taxable ? $base : 0, $owed ? (string) $iss['rate'] : '0', $issAmount,
                ['withheld' => $iss['withheld'] && $issAmount > 0, 'municipality' => $iss['municipality'], 'in_das' => $iss['in_das'] && ! $iss['withheld']], $iss['rule']['id'] ?? null);
            $this->memory[] = match (true) {
                ! $taxable => 'ISS: operação não tributável (tribISSQN '.$iss['taxation'].')',
                ! $owed => 'ISS: recolhido no DAS (Simples Nacional), sem destaque',
                default => "ISS = {$this->money($base)} × {$this->rate((string) $iss['rate'])} = {$this->money($issAmount)}".($iss['withheld'] ? ' (retido pelo tomador)' : ''),
            };
            if ($iss['withheld']) {
                $withheld += $issAmount;
            }
        }
        $retentions = $determination['retentions'] ?? [];
        $amounts = array_map(fn ($rate) => $this->pct($net, $rate), $retentions);
        $pcc = ($amounts['ret_pis'] ?? 0) + ($amounts['ret_cofins'] ?? 0) + ($amounts['ret_csll'] ?? 0);
        foreach ($amounts as $tax => $amount) {
            $group = in_array($tax, ['ret_pis', 'ret_cofins', 'ret_csll'], true) ? $pcc : $amount;
            $dispensed = $group <= 1000;
            $final = $dispensed ? 0 : $amount;
            $this->row($tax, null, $net, $retentions[$tax], $final, $dispensed ? ['dispensed' => true] : null, null);
            $withheld += $final;
        }
        if ($amounts !== []) {
            $this->memory[] = 'Retenções na fonte: '.implode('; ', array_map(fn ($tax) => strtoupper(substr($tax, 4))." {$this->rate($retentions[$tax])} = {$this->money($amounts[$tax])}", array_keys($amounts)))
                .($pcc > 0 && $pcc <= 1000 ? ' — PIS/COFINS/CSLL dispensados (até R$ 10,00)' : '');
        }
        $regular = in_array($context['regime'], ['presumido', 'real'], true);
        [$pis, $cofins] = $this->pisCofins($determination['pis_cofins'] ?? null, $net, 0);
        $this->ibsCbs($determination['ibs_cbs'] ?? null, $net - ($regular ? $issAmount : 0) - $pis - $cofins);
        if ($withheld > 0) {
            $this->memory[] = 'Retido pelo tomador (sai do valor a receber) = '.$this->money($withheld);
        }

        return ['rows' => $this->rows, 'added_cents' => 0, 'withheld_cents' => $withheld, 'memory' => $this->memory, 'errors' => $this->errors];
    }

    private function ipi(?array $ipi, int $net): int
    {
        if ($ipi === null) {
            return 0;
        }
        $taxed = in_array($ipi['cst'], self::IPI_TAXED, true);
        $amount = $taxed ? $this->pct($net, $ipi['rate']) : 0;
        $this->row('ipi', $ipi['cst'], $taxed ? $net : 0, $taxed ? $ipi['rate'] : '0', $amount, ['enquadramento' => $ipi['enquadramento'] ?? '999'], $ipi['rule']['id'] ?? null);
        if ($taxed) {
            $this->memory[] = "IPI = {$this->money($net)} × {$this->rate($ipi['rate'])} = {$this->money($amount)}";
        }

        return $amount;
    }

    /** @return array{0: int, 1: int, 2: int} ICMS destacado, base do ICMS, ICMS próprio a deduzir da ST */
    private function icms(?array $icms, array $context, int $net, int $ipi, ?string $snCreditRate): array
    {
        if ($icms === null) {
            return [0, 0, 0];
        }
        $rate = $icms['rate'] ?? '0';
        $gross = $net + ($context['final_consumer'] ? $ipi : 0);
        $base = isset($icms['base_reduction_pct']) ? $this->reduce($gross, $icms['base_reduction_pct']) : $gross;
        $taxed = in_array($icms['code'], $icms['code_type'] === 'cst' ? self::TAXED_CST : self::TAXED_CSOSN, true);
        $own = $this->pct($base, $rate); // usado também como "ICMS próprio" na dedução da ST do Simples

        if (! $taxed) {
            $this->row('icms', $icms['code'], 0, '0', 0, ['not_taxed' => true], $icms['rule']['id'] ?? null);
            $this->memory[] = "ICMS: {$icms['code_type']} {$icms['code']} sem destaque do imposto próprio";
            if (in_array($icms['code'], ['101', '201'], true)) {
                $this->snCredit($icms, $net, $snCreditRate);
            }

            return [0, 0, $own];
        }

        $deferred = isset($icms['deferral_pct']) ? $this->pct($own, $icms['deferral_pct']) : 0;
        $amount = $own - $deferred;
        $details = array_filter(['base_before_reduction_cents' => $base !== $gross ? $gross : null, 'reduction_pct' => $icms['base_reduction_pct'] ?? null, 'deferred_cents' => $deferred ?: null, 'deferral_pct' => $deferred ? $icms['deferral_pct'] : null, 'ipi_in_base' => $gross !== $net ?: null]);
        $this->row('icms', $icms['code'], $base, $rate, $amount, $details, $icms['rule']['id'] ?? null);
        $this->memory[] = 'ICMS: base '.$this->money($base).($base !== $gross ? ' (redução de '.$this->rate($icms['base_reduction_pct']).' sobre '.$this->money($gross).')' : '')
            ." × {$this->rate($rate)} = {$this->money($own)}".($deferred ? ' − diferido '.$this->money($deferred).' = '.$this->money($amount) : '');
        if (! empty($icms['fcp_rate'])) {
            $fcp = $this->pct($base, $icms['fcp_rate']);
            $this->row('fcp', null, $base, $icms['fcp_rate'], $fcp, null, $icms['rule']['id'] ?? null);
            $this->memory[] = "FCP = {$this->money($base)} × {$this->rate($icms['fcp_rate'])} = {$this->money($fcp)}";
        }

        return [$amount, $base, $amount];
    }

    private function snCredit(array $icms, int $net, ?string $rate): void
    {
        if ($rate === null) {
            $this->errors[] = 'Informe a alíquota de crédito do Simples Nacional do mês (CSOSN '.$icms['code'].').';

            return;
        }
        $credit = $this->pct($net, $rate);
        $this->row('icms_sn_credit', $icms['code'], $net, $rate, $credit, null, $icms['rule']['id'] ?? null);
        $this->memory[] = "Crédito do Simples ao adquirente = {$this->money($net)} × {$this->rate($rate)} = {$this->money($credit)}";
    }

    /** @return array{0: int, 1: int} ICMS-ST e FCP-ST */
    private function icmsSt(?array $st, int $net, int $ipi, string $quantity, int $own): array
    {
        if ($st === null) {
            return [0, 0];
        }
        if (! empty($st['pauta_cents'])) {
            $gross = (int) $this->roundHalfUp(bcmul((string) $st['pauta_cents'], $quantity, 6));
            $how = 'pauta '.$this->money((int) $st['pauta_cents'])." × {$quantity}";
        } else {
            $mva = $st['mva_adjusted_pct'] ?? $st['mva_pct'] ?? '0';
            $gross = (int) $this->roundHalfUp(bcmul((string) ($net + $ipi), bcadd('1', bcdiv($mva, '100', 10), 10), 6));
            $how = '('.$this->money($net + $ipi).") × (1 + {$this->rate($mva)})";
        }
        $base = isset($st['base_reduction_pct']) ? $this->reduce($gross, $st['base_reduction_pct']) : $gross;
        $full = $this->pct($base, $st['internal_rate'] ?? '0');
        $amount = max(0, $full - $own);
        $this->row('icms_st', null, $base, $st['internal_rate'] ?? '0', $amount, array_filter([
            'mva_pct' => $st['mva_pct'] ?? null, 'mva_adjusted_pct' => ($st['mva_adjusted'] ?? false) ? $st['mva_adjusted_pct'] : null,
            'pauta_cents' => $st['pauta_cents'] ?? null, 'own_icms_cents' => $own, 'reduction_pct' => $st['base_reduction_pct'] ?? null,
        ], fn ($v) => $v !== null), $st['rule']['id'] ?? null);
        $this->memory[] = "ICMS-ST: base {$how} = {$this->money($base)} × {$this->rate($st['internal_rate'] ?? '0')} = {$this->money($full)} − ICMS próprio {$this->money($own)} = {$this->money($amount)}";
        $fcpSt = 0;
        if (! empty($st['fcp_st_rate'])) {
            $fcpSt = $this->pct($base, $st['fcp_st_rate']);
            $this->row('fcp_st', null, $base, $st['fcp_st_rate'], $fcpSt, null, $st['rule']['id'] ?? null);
            $this->memory[] = "FCP-ST = {$this->money($base)} × {$this->rate($st['fcp_st_rate'])} = {$this->money($fcpSt)}";
        }

        return [$amount, $fcpSt];
    }

    /**
     * Base única: DIFAL = base × (interna do destino − interestadual).
     * Base dupla: base do destino = (base − ICMS interestadual) ÷ (1 − interna do destino);
     *             DIFAL = base do destino × interna − base × interestadual.
     */
    private function difal(?array $difal, ?array $icms, int $base, array $context): void
    {
        if ($difal === null || $icms === null || $base === 0 || $difal['destination_rate'] === null || $difal['interstate_rate'] === null) {
            return;
        }
        $method = $icms['difal_base'] ?? ($context['recipient_type'] === 'non_contributor' ? 'single' : 'double');
        $inter = $difal['interstate_rate'];
        $dest = $difal['destination_rate'];
        $interAmount = $this->pct($base, $inter);
        if ($method === 'double') {
            $destBase = (int) $this->roundHalfUp(bcdiv((string) ($base - $interAmount), bcsub('1', bcdiv($dest, '100', 10), 10), 6));
            $amount = max(0, $this->pct($destBase, $dest) - $interAmount);
            $this->memory[] = "DIFAL (base dupla): ({$this->money($base)} − {$this->money($interAmount)}) ÷ (1 − {$this->rate($dest)}) = {$this->money($destBase)}; × {$this->rate($dest)} − {$this->money($interAmount)} = {$this->money($amount)}";
        } else {
            $destBase = $base;
            $amount = max(0, $this->pct($base, $dest) - $interAmount);
            $this->memory[] = "DIFAL (base única): {$this->money($base)} × ({$this->rate($dest)} − {$this->rate($inter)}) = {$this->money($amount)}";
        }
        $this->row('difal', null, $destBase, $dest, $amount, ['method' => $method, 'interstate_rate' => $inter, 'payer' => $difal['payer']], $icms['rule']['id'] ?? null);
        if (! empty($icms['destination_fcp_rate'])) {
            $fcp = $this->pct($destBase, $icms['destination_fcp_rate']);
            $this->row('difal_fcp', null, $destBase, $icms['destination_fcp_rate'], $fcp, null, $icms['rule']['id'] ?? null);
            $this->memory[] = "FCP do destino = {$this->money($destBase)} × {$this->rate($icms['destination_fcp_rate'])} = {$this->money($fcp)}";
        }
    }

    /** @return array{0: int, 1: int} */
    private function pisCofins(?array $pc, int $net, int $icmsExcluded): array
    {
        if ($pc === null) {
            return [0, 0];
        }
        $base = max(0, $net - $icmsExcluded);
        $pis = $this->pct($base, $pc['pis_rate']);
        $cofins = $this->pct($base, $pc['cofins_rate']);
        $details = $icmsExcluded > 0 ? ['icms_excluded_cents' => $icmsExcluded] : null;
        $this->row('pis', $pc['cst'], $base, $pc['pis_rate'], $pis, $details, $pc['rule']['id'] ?? null);
        $this->row('cofins', $pc['cst'], $base, $pc['cofins_rate'], $cofins, $details, $pc['rule']['id'] ?? null);
        if ($pis + $cofins > 0) {
            $this->memory[] = 'PIS/COFINS: base '.$this->money($net).($icmsExcluded ? ' − ICMS '.$this->money($icmsExcluded).' (Tema 69)' : '')
                ." = {$this->money($base)}; PIS {$this->rate($pc['pis_rate'])} = {$this->money($pis)}; COFINS {$this->rate($pc['cofins_rate'])} = {$this->money($cofins)}";
        }

        return [$pis, $cofins];
    }

    private function ibsCbs(?array $ibs, int $base): void
    {
        if ($ibs === null) {
            return;
        }
        $base = max(0, $base);
        $parts = [];
        foreach (['cbs' => 'cbs_rate', 'ibs_uf' => 'ibs_uf_rate', 'ibs_mun' => 'ibs_mun_rate'] as $tax => $key) {
            $amount = $this->pct($base, $ibs[$key]);
            $this->row($tax, $ibs['cst'], $base, $ibs[$key], $amount, ['class_trib' => $ibs['class_trib']], $ibs['rule']['id'] ?? null);
            $parts[] = strtoupper(str_replace('_', ' ', $tax))." {$this->rate($ibs[$key])} = {$this->money($amount)}";
        }
        $this->memory[] = "CBS/IBS: base {$this->money($base)} (sem ICMS, PIS e COFINS); ".implode('; ', $parts);
    }

    private function row(string $tax, ?string $code, int $base, string $rate, int $amount, ?array $details, ?string $ruleId): void
    {
        $this->rows[] = ['tax' => $tax, 'code' => $code, 'base_cents' => $base, 'rate' => bcadd($rate, '0', 4), 'amount_cents' => $amount, 'details' => $details ?: null, 'rule_id' => $ruleId];
    }

    /** base × percentual ÷ 100, arredondado meio-para-cima no centavo. */
    private function pct(int $cents, string $rate): int
    {
        return (int) $this->roundHalfUp(bcdiv(bcmul((string) $cents, $rate, 8), '100', 8));
    }

    private function reduce(int $cents, string $reduction): int
    {
        return (int) $this->roundHalfUp(bcmul((string) $cents, bcsub('1', bcdiv($reduction, '100', 10), 10), 8));
    }

    private function roundHalfUp(string $value): string
    {
        return bccomp($value, '0', 8) >= 0 ? bcadd($value, '0.5', 0) : bcsub($value, '0.5', 0);
    }

    private function money(int $cents): string
    {
        return 'R$ '.number_format($cents / 100, 2, ',', '.');
    }

    private function rate(string $rate): string
    {
        return rtrim(rtrim(number_format((float) $rate, 4, ',', ''), '0'), ',').'%';
    }
}
