<?php

namespace App\Modules\Fiscal\Services;

use App\Modules\Fiscal\Models\FiscalRule;
use App\Modules\Fiscal\Support\FiscalContext;
use Illuminate\Support\Facades\DB;

/**
 * Determina a tributação de um item: qual CFOP, CST/CSOSN, alíquotas, ST, DIFAL, PIS/COFINS, IPI e CBS/IBS —
 * e POR QUÊ (regra escolhida, condições que a tornaram a mais específica, fonte legal, se foi conferida).
 * Não calcula valores (etapa 9.3): devolve os parâmetros que o cálculo vai usar.
 */
class TaxDetermination
{
    /** CST/CSOSN em que o ICMS próprio é destacado na nota. */
    private const TAXED_CST = ['00', '10', '20', '51', '70', '90'];

    private const TAXED_CSOSN = ['900'];

    /** Com ST de responsabilidade do emitente, o CST/CSOSN muda para a versão "com ST". */
    private const WITH_ST = ['00' => '10', '20' => '70', '40' => '30', '41' => '30', '90' => '90', '101' => '201', '102' => '202', '103' => '203', '300' => '202', '400' => '202', '900' => '900'];

    /** @var list<string> */
    private array $errors = [];

    /** @var list<string> */
    private array $warnings = [];

    public function __construct(private RuleResolver $resolver, private IcmsRateResolver $rates) {}

    /** @return array<string, mixed> */
    public function determine(FiscalContext $context): array
    {
        $this->errors = [];
        $this->warnings = [];

        if ($context->isService()) {
            return $this->service($context);
        }
        $icms = $this->icms($context);
        $st = $this->icmsSt($context, $icms);
        if ($st !== null && $icms !== null) {
            $icms = $this->withSt($icms, $context);
        }
        $result = [
            'context' => $context->toArray(),
            'icms' => $icms,
            'icms_st' => $st,
            'difal' => $this->difal($context, $icms),
            'cfop' => $this->cfop($context, $icms, $st !== null),
            'ipi' => $this->simple('ipi', $context, required: false),
            'pis_cofins' => $this->simple('pis_cofins', $context, required: true),
            'ibs_cbs' => $this->simple('ibs_cbs', $context, required: false),
        ];

        return $result + ['errors' => $this->errors, 'warnings' => array_values(array_unique($this->warnings))];
    }

    /**
     * Serviço: ISS (município de incidência + item da LC 116), PIS/COFINS e CBS/IBS. Sem CFOP, ICMS e IPI.
     * As retenções federais vêm do cadastro do serviço e valem quando o tomador é pessoa jurídica.
     *
     * @return array<string, mixed>
     */
    private function service(FiscalContext $context): array
    {
        $iss = $this->simple('iss', $context, required: true);
        if ($iss !== null) {
            $iss += ['taxation' => '1', 'withholding' => 'never'];
            $iss['withheld'] = match ($iss['withholding']) {
                'always' => true,
                'company_customer' => $context->recipientIsCompany,
                default => false,
            };
            $iss['municipality'] = $context->municipality;
            $iss['in_das'] = in_array($context->regime, ['simples', 'mei'], true);
        }
        if ($context->nationalTaxCode === null) {
            $this->warnings[] = 'Serviço sem o código de tributação nacional (cTribNac): obrigatório para emitir a NFS-e.';
        }

        return [
            'context' => $context->toArray(),
            'icms' => null, 'icms_st' => null, 'difal' => null, 'cfop' => null, 'ipi' => null,
            'iss' => $iss,
            'retentions' => $this->retentions($context),
            'pis_cofins' => $this->simple('pis_cofins', $context, required: true),
            'ibs_cbs' => $this->simple('ibs_cbs', $context, required: false),
            'errors' => $this->errors, 'warnings' => array_values(array_unique($this->warnings)),
        ];
    }

    /**
     * Retenções federais na fonte (tomador PJ): PIS 0,65% + COFINS 3% + CSLL 1% (Lei 10.833/2003, art. 30), IRRF 1,5%
     * (serviços profissionais, RIR/2018 art. 714) ou 1% (limpeza, vigilância, locação de mão de obra, art. 716) e
     * INSS 11% (cessão de mão de obra/empreitada, Lei 8.212/1991, art. 31). Optante do Simples não sofre PIS/COFINS/CSLL
     * nem IRRF (IN RFB 459/2004, art. 3º; IN 1.234/2012); o INSS vale para todos (conferir os anexos do Simples).
     *
     * @return array<string, string> tributo → alíquota
     */
    private function retentions(FiscalContext $context): array
    {
        if (! $context->recipientIsCompany || $context->federalRetentions === []) {
            return [];
        }
        $simples = in_array($context->regime, ['simples', 'mei'], true);
        $rates = [];
        foreach ($context->federalRetentions as $kind) {
            if ($kind === 'inss') {
                $rates['ret_inss'] = '11.00';
            } elseif (! $simples && $kind === 'pis_cofins_csll') {
                $rates += ['ret_pis' => '0.65', 'ret_cofins' => '3.00', 'ret_csll' => '1.00'];
            } elseif (! $simples && in_array($kind, ['irrf_1_5', 'irrf_1'], true)) {
                $rates['ret_irrf'] = $kind === 'irrf_1_5' ? '1.50' : '1.00';
            }
        }
        if ($simples && array_diff($context->federalRetentions, ['inss']) !== []) {
            $this->warnings[] = 'Prestador do Simples Nacional: sem retenção de PIS/COFINS/CSLL e IRRF.';
        }

        return $rates;
    }

    /** @return ?array<string, mixed> */
    private function icms(FiscalContext $context): ?array
    {
        $pick = $this->pick('icms', $context, required: true);
        if ($pick === null) {
            return null;
        }
        [$rule, $info] = $pick;
        $field = $context->usesCsosn() ? 'csosn' : 'cst';
        $code = $rule->result[$field] ?? null;
        if ($code === null) {
            $this->errors[] = "A regra de ICMS \"{$rule->name}\" não informa o ".strtoupper($field)." para empresa com CRT {$context->crt}.";

            return null;
        }
        $rate = $this->rate($rule->result['rate'], $context->ufOrigin, $context->ufDestination, $context);

        return [
            'code_type' => $field,
            'code' => $code,
            'description' => $this->cstDescription($field === 'cst' ? 'icms' : 'csosn', $code),
            'taxed' => in_array($code, $field === 'cst' ? self::TAXED_CST : self::TAXED_CSOSN, true),
            'rate' => $rate['rate'] ?? null,
            'rate_source' => $rate['source'] ?? null,
            'base_reduction_pct' => $rule->result['base_reduction_pct'] ?? null,
            'deferral_pct' => $rule->result['deferral_pct'] ?? null,
            'fcp_rate' => $rule->result['fcp_rate'] ?? null,
            'exemption_reason' => $rule->result['exemption_reason'] ?? null,
            'destination_rate' => $rule->result['destination_rate'] ?? null,
            'destination_fcp_rate' => $rule->result['destination_fcp_rate'] ?? null,
            'difal_base' => $rule->result['difal_base'] ?? null,
            'rule' => $info,
        ];
    }

    /**
     * ICMS-ST de responsabilidade do emitente (substituto). MVA ajustada nas interestaduais quando a alíquota
     * interestadual é menor que a interna do destino: [(1 + MVA) × (1 − ALQ inter) / (1 − ALQ intra)] − 1.
     *
     * @param  ?array<string, mixed>  $icms
     * @return ?array<string, mixed>
     */
    private function icmsSt(FiscalContext $context, ?array $icms): ?array
    {
        $pick = $this->pick('icms_st', $context, required: false);
        if ($pick === null) {
            return null;
        }
        [$rule, $info] = $pick;
        $r = $rule->result;
        $internal = $this->rate($r['internal_rate'], $context->ufDestination, $context->ufDestination, $context);
        $interstate = $context->scope() === 'interstate' ? $this->rates->resolve($context->ufOrigin, $context->ufDestination, $context->date, $context->productOrigin) : null;
        $mva = isset($r['mva_pct']) ? $this->dec($r['mva_pct']) : null;
        $adjusted = $mva;
        if ($mva !== null && ($r['adjust_mva'] ?? false) && $interstate !== null && $internal !== null && bccomp($interstate['rate'], $internal['rate'], 4) < 0) {
            $factor = bcdiv(
                bcmul(bcadd('1', bcdiv($mva, '100', 10), 10), bcsub('1', bcdiv($interstate['rate'], '100', 10), 10), 10),
                bcsub('1', bcdiv($internal['rate'], '100', 10), 10),
                10,
            );
            $adjusted = $this->round(bcmul(bcsub($factor, '1', 10), '100', 10), 4);
        }

        return [
            'mva_pct' => $mva,
            'mva_adjusted_pct' => $adjusted,
            'mva_adjusted' => $adjusted !== $mva,
            'pauta_cents' => $r['pauta_cents'] ?? null,
            'internal_rate' => $internal['rate'] ?? null,
            'internal_rate_source' => $internal['source'] ?? null,
            'interstate_rate' => $interstate['rate'] ?? ($icms['rate'] ?? null),
            'base_reduction_pct' => $r['base_reduction_pct'] ?? null,
            'fcp_st_rate' => $r['fcp_st_rate'] ?? null,
            'rule' => $info,
        ];
    }

    /** @param  array<string, mixed>  $icms */
    private function withSt(array $icms, FiscalContext $context): array
    {
        $new = self::WITH_ST[$icms['code']] ?? null;
        if ($new === null) {
            $this->errors[] = "O {$icms['code_type']} {$icms['code']} não combina com ICMS-ST retido pelo emitente. Revise a regra de ICMS.";

            return $icms;
        }
        if ($new !== $icms['code']) {
            $icms['reason_code_changed'] = "{$icms['code']} → {$new}: com ICMS-ST retido pelo emitente.";
            $icms['code'] = $new;
            $icms['description'] = $this->cstDescription($icms['code_type'] === 'cst' ? 'icms' : 'csosn', $new);
            $icms['taxed'] = in_array($new, $icms['code_type'] === 'cst' ? self::TAXED_CST : self::TAXED_CSOSN, true);
        }

        return $icms;
    }

    /**
     * DIFAL: saída interestadual a consumidor final. Não contribuinte → recolhe o remetente (EC 87/2015, LC 190/2022);
     * contribuinte (uso/consumo ou ativo) → recolhe o destinatário.
     *
     * @param  ?array<string, mixed>  $icms
     * @return ?array<string, mixed>
     */
    private function difal(FiscalContext $context, ?array $icms): ?array
    {
        $applies = $context->scope() === 'interstate' && $context->finalConsumer && $context->operation->direction === 'out'
            && in_array($context->operation->kind, ['sale', 'bonus'], true);
        if (! $applies || $icms === null) {
            return null;
        }
        $destination = $icms['destination_rate'] !== null
            ? ['rate' => $this->dec($icms['destination_rate']), 'source' => 'regra']
            : $this->rate('auto', $context->ufDestination, $context->ufDestination, $context);

        return [
            'payer' => $context->recipientType === 'non_contributor' ? 'sender' : 'recipient',
            'interstate_rate' => $icms['rate'],
            'destination_rate' => $destination['rate'] ?? null,
            'destination_rate_source' => $destination['source'] ?? null,
            'legal_act' => 'CF art. 155, §2º, VII e VIII (EC 87/2015); LC 87/1996 com a redação da LC 190/2022',
        ];
    }

    /**
     * CFOP: regra específica de CFOP, se houver; senão o mapa da natureza da operação pela natureza do item e
     * pela situação de ST. Primeiro dígito tem de bater com o sentido e o âmbito (5/6 saída, 1/2 entrada).
     *
     * @param  ?array<string, mixed>  $icms
     * @return ?array<string, mixed>
     */
    private function cfop(FiscalContext $context, ?array $icms, bool $stSubstitute): ?array
    {
        $scope = $context->scope();
        $pick = $this->pick('cfop', $context, required: false);
        if ($pick !== null) {
            [$rule, $info] = $pick;
            $code = $rule->result['code'];
            $reason = 'Regra de CFOP';
        } else {
            $nature = $context->itemNature;
            $key = match (true) {
                $stSubstitute => "st_substitute_{$nature}",
                in_array($icms['code'] ?? null, ['60', '500'], true) => 'st_substituted',
                $scope === 'interstate' && $context->recipientType === 'non_contributor' => "non_contributor_{$nature}",
                default => $nature,
            };
            $map = $context->operation->cfops;
            $code = $map[$key][$scope] ?? $map[$nature][$scope] ?? null;
            $info = null;
            $reason = "Natureza da operação \"{$context->operation->name}\" ({$key})";
            if ($code === null) {
                $this->errors[] = "A natureza \"{$context->operation->name}\" não tem CFOP para {$key} em operação ".($scope === 'state' ? 'interna' : 'interestadual').'.';

                return null;
            }
        }
        $expected = ($context->operation->direction === 'out' ? 5 : 1) + ($scope === 'interstate' ? 1 : 0);
        if ((int) $code[0] !== $expected) {
            $this->errors[] = "CFOP {$code} não serve para operação ".($context->operation->direction === 'out' ? 'de saída' : 'de entrada').' '.($scope === 'state' ? 'interna' : 'interestadual')." (deve começar com {$expected}).";
        }

        return ['code' => $code, 'description' => DB::table('fiscal_cfops')->where('code', $code)->value('description'), 'reason' => $reason, 'rule' => $info];
    }

    /** IPI, PIS/COFINS e CBS/IBS: o resultado da regra vai como está. @return ?array<string, mixed> */
    private function simple(string $tax, FiscalContext $context, bool $required): ?array
    {
        $pick = $this->pick($tax, $context, $required);
        if ($pick === null) {
            return null;
        }
        [$rule, $info] = $pick;

        return $rule->result + ['rule' => $info];
    }

    /** @return ?array{0: FiscalRule, 1: array<string, mixed>} */
    private function pick(string $tax, FiscalContext $context, bool $required): ?array
    {
        $found = $this->resolver->resolve($tax, $context);
        $label = FiscalRule::TAXES[$tax];
        if ($found['conflict'] !== null) {
            $names = implode('", "', array_column($found['conflict'], 'name'));
            $this->errors[] = "Conflito nas regras de {$label}: \"{$names}\" têm a mesma especificidade. Torne uma delas mais específica ou encerre a vigência de outra.";

            return null;
        }
        if ($found['rule'] === null) {
            if ($required) {
                $this->errors[] = "Nenhuma regra de {$label} para \"{$context->operation->name}\" de {$context->ufOrigin} para {$context->ufDestination} ({$context->regime}) em ".$context->date->format('d/m/Y').'.';
            }

            return null;
        }
        $rule = $found['rule'];
        if (! $rule->validated) {
            $this->warnings[] = "Regra de {$label} \"{$rule->name}\" ainda não foi conferida pelo contador.";
        }

        return [$rule, [
            'id' => $rule->id,
            'name' => $rule->name,
            'source' => $rule->tenant_id === null ? 'platform' : 'company',
            'legal_act' => $rule->legal_act,
            'validated' => $rule->validated,
            'valid_from' => $rule->valid_from->toDateString(),
            'score' => $found['score'],
            'candidates' => $found['candidates'],
            'matched' => $found['matched'],
        ]];
    }

    /** @return ?array{rate: string, source: string} */
    private function rate(mixed $configured, string $from, string $to, FiscalContext $context): ?array
    {
        if ($configured !== 'auto') {
            return ['rate' => $this->dec($configured), 'source' => 'regra'];
        }
        $found = $this->rates->resolve($from, $to, $context->date, $context->productOrigin);
        if ($found === null) {
            $this->errors[] = "Sem alíquota de ICMS vigente de {$from} para {$to} em ".$context->date->format('d/m/Y').' na tabela oficial.';

            return null;
        }
        if (! $found['validated']) {
            $this->warnings[] = "Alíquota interna de {$from} ({$this->trim($found['rate'])}%) ainda não foi conferida pelo contador.";
        }

        return ['rate' => $found['rate'], 'source' => $found['legal_act']];
    }

    private function cstDescription(string $tax, string $code): ?string
    {
        return DB::table('fiscal_csts')->where('tax', $tax)->where('code', $code)->value('description');
    }

    private function dec(mixed $value): string
    {
        return bcadd((string) $value, '0', 4);
    }

    private function round(string $value, int $scale): string
    {
        $shift = bcpow('10', (string) ($scale + 1));
        $raw = bcmul($value, $shift, 0);
        $last = (int) substr($raw, -1);
        $base = bcdiv($raw, '10', 0);
        if ($last >= 5) {
            $base = bcadd($base, str_starts_with($raw, '-') ? '-1' : '1', 0);
        }

        return bcdiv($base, bcpow('10', (string) $scale), $scale);
    }

    private function trim(string $rate): string
    {
        return rtrim(rtrim($rate, '0'), '.');
    }
}
