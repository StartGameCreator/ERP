<?php

namespace App\Modules\Fiscal\Sped;

use App\Modules\Fiscal\Models\FiscalEmitter;
use App\Modules\Fiscal\Services\Assessments\RevenueQuery;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Support\Carbon;

/**
 * EFD-Contribuições (PIS/COFINS) da empresa num mês, com todos os estabelecimentos — Guia Prático da EFD-Contribuições.
 *
 * Regime: Lucro Real → não cumulativo (0110 COD_INC_TRIB 1, rateio proporcional); Presumido → cumulativo
 * (COD_INC_TRIB 2, regime de competência detalhado, IND_REG_CUM 9).
 * Bloco 0: 0140 por estabelecimento, com os seus 0150/0190/0200. Bloco C: C010 por estabelecimento; C100 + C170 para
 *   NF-e, C100 + C175 para NFC-e; entradas com crédito (C170 CST 50) só no não cumulativo.
 * Bloco M: M100/M105 e M500/M505 (créditos), M200/M205/M210 e M600/M605/M610 (contribuição), M400/M410 e M800/M810
 *   (receitas não tributadas, CST 04 a 09). Blocos A, D, F, I, P e 1: sem movimento.
 */
final class EfdContribuicoes
{
    /** CST de saída tributada → código da contribuição no M210/M610 (não cumulativo, cumulativo). */
    private const COD_CONT = ['01' => ['01', '51'], '02' => ['02', '52'], '03' => ['03', '53'], '05' => ['01', '51']];

    /** Códigos de receita do DARF (M205/M605): [não cumulativo, cumulativo]. */
    private const COD_REC = ['pis' => ['691201', '810902'], 'cofins' => ['585601', '217201']];

    /**
     * @param  'presumido'|'real'  $regime
     * @return array{content: string, lines: int, report: array{errors: list<string>, warnings: list<string>, totals: array<string, int>}}
     */
    public static function generate(Tenant $tenant, Carbon $period, string $regime): array
    {
        $nonCumulative = $regime === 'real';
        $w = new SpedWriter('contribuicoes');
        $errors = [];
        $warnings = [];
        $branches = Branch::query()->where('tenant_id', $tenant->id)->whereNotNull('uf')->orderByDesc('is_headquarters')->orderBy('name')->get();
        $head = $branches->firstWhere('is_headquarters', true) ?? $branches->first();
        if ($head === null) {
            throw new \RuntimeException('A empresa não tem estabelecimento com UF.');
        }
        $from = $period->copy()->startOfMonth();
        $to = $period->copy()->endOfMonth();

        $collected = [];
        foreach ($branches as $branch) {
            $data = new SpedData($tenant, $branch, $period);
            $collected[] = ['branch' => $branch, 'data' => $data, 'outputs' => $data->outputs(), 'entries' => $nonCumulative ? $data->entries() : []];
        }

        $w->add('0000', [Layouts::CONTRIBUICOES_VERSION, '0', '', '', SpedWriter::date($from), SpedWriter::date($to), mb_substr($tenant->legal_name, 0, 100),
            SpedWriter::digits($head->cnpj ?: $tenant->tax_id), $head->uf, $head->city_ibge, '', '00', self::activity($tenant)]);
        $w->add('0001', ['0']);
        SpedCommon::accountant($w, $tenant);
        $w->add('0110', $nonCumulative ? ['1', '2', '1', ''] : ['2', '', '', '9']);
        foreach ($collected as $c) {
            $b = $c['branch'];
            $w->add('0140', [$b->code, mb_substr($tenant->legal_name, 0, 100), SpedWriter::digits($b->cnpj), $b->uf, SpedWriter::digits($b->state_registration), $b->city_ibge,
                SpedWriter::digits($b->municipal_registration), '']);
            SpedCommon::references($w, $c['data']);
        }
        $w->closeBlock('0');
        $w->add('A001', ['1']);
        $w->closeBlock('A');

        // Bloco C
        $debits = ['pis' => [], 'cofins' => []];   // COD_CONT|alíquota → receita, base, valor
        $notTaxed = ['pis' => [], 'cofins' => []]; // CST → NAT_REC → receita
        $credits = ['pis' => [], 'cofins' => []];  // NAT_BC_CRED → base, crédito
        $hasDocs = collect($collected)->contains(fn ($c) => $c['outputs'] !== [] || $c['entries'] !== []);
        $w->add('C001', [$hasDocs ? '0' : '1']);
        foreach ($collected as $c) {
            if ($c['outputs'] === [] && $c['entries'] === []) {
                continue;
            }
            $w->add('C010', [SpedWriter::digits($c['branch']->cnpj), '2']);
            foreach ($c['outputs'] as $o) {
                $doc = $o['doc'];
                SpedCommon::c100($w, '1', '0', $o['participant'], $o['model'], $o['cod_sit'], (int) $doc->series, (int) $doc->number, $doc->access_key,
                    Carbon::parse($doc->issued_at), Carbon::parse($doc->issued_at), (int) $doc->total_cents, $doc->payment_term_id ? '1' : '0', SpedCommon::sums($o['lines']));
                if ($o['cod_sit'] !== '00') {
                    continue;
                }
                foreach ($o['lines'] as $l) {
                    if ($l['pis'] === null || $l['cofins'] === null) {
                        $warnings[] = "Item {$l['code']} vendido sem PIS/COFINS calculado: informado com CST 49 (outras saídas).";
                    }
                    foreach (['pis', 'cofins'] as $tax) {
                        self::accumulateDebit($debits[$tax], $notTaxed[$tax], $l, $tax, $nonCumulative);
                    }
                }
                $o['model'] === 65 ? self::c175($w, $o['lines']) : self::c170Outputs($w, $o['lines']);
            }
            foreach ($c['entries'] as $e) {
                $doc = $e['doc'];
                $sums = SpedCommon::sums($e['lines']);
                SpedCommon::c100($w, '0', '1', $e['participant'], (int) $doc->model, '00', (int) $doc->series, (int) $doc->number, $doc->access_key,
                    Carbon::parse($doc->issued_at), Carbon::parse($doc->received_at), (int) $doc->total_cents, count(json_decode((string) $doc->installments, true) ?? []) > 0 ? '1' : '0', $sums);
                foreach ($e['lines'] as $n => $l) {
                    $credit = $l['pis_credit_cents'] > 0;
                    $cst = $credit ? '50' : '70';
                    $base = $credit ? $l['pis_cofins_base_cents'] : 0;
                    $w->add('C170', [$n + 1, $l['code'], '', SpedWriter::qty($l['quantity']), $l['unit'], SpedWriter::money($l['gross_cents']), SpedWriter::money($l['discount_cents']), '0',
                        $l['cst_icms'], $l['cfop'], '', '', '', '', '', '', '', '', '', '', '', '', '',
                        $cst, SpedWriter::money($base), $credit ? '1,6500' : '', '', '', SpedWriter::money($l['pis_credit_cents']),
                        $cst, SpedWriter::money($base), $credit ? '7,6000' : '', '', '', SpedWriter::money($l['cofins_credit_cents']), '']);
                    if ($credit) {
                        $nat = $l['credit_nature'];
                        foreach (['pis' => 'pis_credit_cents', 'cofins' => 'cofins_credit_cents'] as $tax => $field) {
                            $credits[$tax][$nat]['base'] = ($credits[$tax][$nat]['base'] ?? 0) + $base;
                            $credits[$tax][$nat]['credit'] = ($credits[$tax][$nat]['credit'] ?? 0) + $l[$field];
                        }
                    }
                }
            }
        }
        $w->closeBlock('C');
        foreach (['D', 'F', 'I'] as $block) {
            $w->add("{$block}001", ['1']);
            $w->closeBlock($block);
        }

        // Bloco M
        $w->add('M001', ['0']);
        $result = [];
        foreach (['pis' => ['M100', 'M105', 'M200', 'M205', 'M210', 'M400', 'M410', '1,6500'], 'cofins' => ['M500', 'M505', 'M600', 'M605', 'M610', 'M800', 'M810', '7,6000']] as $tax => $regs) {
            [$rCred, $rCredDet, $rTot, $rRec, $rCont, $rNt, $rNtDet, $basicRate] = $regs;
            $contribution = array_sum(array_column($debits[$tax], 'amount'));
            $creditTotal = array_sum(array_column($credits[$tax], 'credit'));
            $used = min($creditTotal, $contribution);
            if ($creditTotal > 0) {
                $w->add($rCred, ['101', '0', SpedWriter::money(array_sum(array_column($credits[$tax], 'base'))), $basicRate, '', '', SpedWriter::money($creditTotal), '0,00', '0,00', '0,00',
                    SpedWriter::money($creditTotal), $used === $creditTotal ? '0' : '1', SpedWriter::money($used), SpedWriter::money($creditTotal - $used)]);
                ksort($credits[$tax]);
                foreach ($credits[$tax] as $nat => $v) {
                    $w->add($rCredDet, [$nat, '50', SpedWriter::money($v['base']), '', SpedWriter::money($v['base']), SpedWriter::money($v['base']), '', '', '']);
                }
            }
            $nc = $nonCumulative ? $contribution : 0;
            $cum = $nonCumulative ? 0 : $contribution;
            $ncDue = max(0, $nc - $used);
            $w->add($rTot, array_map(fn ($c) => SpedWriter::money($c), [$nc, $used, 0, $ncDue, 0, 0, $ncDue, $cum, 0, 0, $cum, $ncDue + $cum]));
            if ($ncDue + $cum > 0) {
                $w->add($rRec, [$nonCumulative ? '08' : '12', self::COD_REC[$tax][$nonCumulative ? 0 : 1], SpedWriter::money($ncDue + $cum)]);
            }
            ksort($debits[$tax]);
            foreach ($debits[$tax] as $key => $v) {
                [$codCont, $rate] = explode('|', $key);
                $w->add($rCont, [$codCont, SpedWriter::money($v['revenue']), SpedWriter::money($v['base']), '0,00', '0,00', SpedWriter::money($v['base']), SpedWriter::rate($rate, 4), '', '',
                    SpedWriter::money($v['amount']), '0,00', '0,00', '', '', SpedWriter::money($v['amount'])]);
            }
            ksort($notTaxed[$tax]);
            foreach ($notTaxed[$tax] as $cst => $natures) {
                $w->add($rNt, [$cst, SpedWriter::money(array_sum($natures)), '', '']);
                foreach ($natures as $nat => $revenue) {
                    if ($nat === '') {
                        $errors[] = "Receita com CST {$cst} de ".strtoupper($tax).' sem natureza da receita (NAT_REC, tabelas 4.3.10 a 4.3.16): informe na regra fiscal.';
                    }
                    $w->add($rNtDet, [$nat, SpedWriter::money($revenue), '', '']);
                }
            }
            $result[$tax] = ['contribution' => $contribution, 'credits' => $creditTotal, 'due' => $ncDue + $cum];
        }
        $w->closeBlock('M');
        $w->add('P001', ['1']);
        $w->closeBlock('P');
        $w->add('1001', ['1']);
        $w->closeBlock('1');
        $content = $w->finish();

        if (RevenueQuery::returnsTotal($tenant->id, $from, $to) > 0) {
            $warnings[] = 'Há devoluções de venda no mês sem nota de entrada própria: não foram abatidas no arquivo (a apuração as abate). Emita a nota de devolução ou ajuste no PVA (M215/M220).';
        }
        if ($nonCumulative && collect($collected)->contains(fn ($c) => $c['entries'] !== [])) {
            $warnings[] = 'Créditos das entradas informados com CST 50 (receita tributada no mercado interno). Se houver receitas não tributadas no mês, o rateio proporcional pede CST 53 a 56: confira com o contador.';
        }
        foreach ($collected as $c) {
            $errors = [...$errors, ...$c['data']->errors];
            $warnings = [...$warnings, ...$c['data']->warnings];
        }

        return ['content' => $content, 'lines' => $w->count(), 'report' => [
            'errors' => array_values(array_unique([...$errors, ...$w->errors])),
            'warnings' => array_values(array_unique($warnings)),
            'totals' => ['outputs' => array_sum(array_map(fn ($c) => count($c['outputs']), $collected)), 'entries' => array_sum(array_map(fn ($c) => count($c['entries']), $collected)),
                'pis_cents' => $result['pis']['contribution'], 'cofins_cents' => $result['cofins']['contribution'], 'pis_credits_cents' => $result['pis']['credits'],
                'cofins_credits_cents' => $result['cofins']['credits'], 'pis_due_cents' => $result['pis']['due'], 'cofins_due_cents' => $result['cofins']['due']],
        ]];
    }

    /**
     * Soma a receita do item na contribuição (CST 01-03/05) ou nas receitas não tributadas (CST 04, 06-09).
     *
     * @param  array<string, array{revenue: int, base: int, amount: int}>  $debits
     * @param  array<string, array<string, int>>  $notTaxed
     * @param  array<string, mixed>  $line
     */
    private static function accumulateDebit(array &$debits, array &$notTaxed, array $line, string $tax, bool $nonCumulative): void
    {
        $row = $line[$tax];
        $revenue = $line['gross_cents'] - $line['discount_cents'];
        $cst = $row['cst'] ?? '49';
        if (isset(self::COD_CONT[$cst]) && ($row['cents'] ?? 0) > 0) {
            $key = self::COD_CONT[$cst][$nonCumulative ? 0 : 1].'|'.$row['rate'];
            $debits[$key]['revenue'] = ($debits[$key]['revenue'] ?? 0) + $revenue;
            $debits[$key]['base'] = ($debits[$key]['base'] ?? 0) + $row['base_cents'];
            $debits[$key]['amount'] = ($debits[$key]['amount'] ?? 0) + $row['cents'];
        } elseif (in_array($cst, ['04', '06', '07', '08', '09'], true)) {
            $nat = (string) ($row['nat_rec'] ?? '');
            $notTaxed[$cst][$nat] = ($notTaxed[$cst][$nat] ?? 0) + $revenue;
        }
    }

    /** @param  list<array<string, mixed>>  $lines */
    private static function c170Outputs(SpedWriter $w, array $lines): void
    {
        foreach ($lines as $n => $l) {
            $pis = $l['pis'] ?? ['cst' => '49', 'base_cents' => 0, 'rate' => null, 'cents' => 0];
            $cofins = $l['cofins'] ?? ['cst' => '49', 'base_cents' => 0, 'rate' => null, 'cents' => 0];
            $w->add('C170', [$n + 1, $l['code'], '', SpedWriter::qty($l['quantity']), $l['unit'], SpedWriter::money($l['gross_cents']), SpedWriter::money($l['discount_cents']), '0',
                $l['cst_icms'], $l['cfop'], '', SpedWriter::money($l['icms_base_cents']), SpedWriter::rate($l['icms_rate']), SpedWriter::money($l['icms_cents']),
                SpedWriter::money($l['st_base_cents']), SpedWriter::rate($l['st_rate']), SpedWriter::money($l['st_cents']), '', $l['ipi']['cst'] ?? '', '',
                $l['ipi'] ? SpedWriter::money($l['ipi']['base_cents']) : '', $l['ipi'] ? SpedWriter::rate($l['ipi']['rate']) : '', $l['ipi'] ? SpedWriter::money($l['ipi']['cents']) : '',
                $pis['cst'], SpedWriter::money($pis['base_cents']), SpedWriter::rate($pis['rate'], 4), '', '', SpedWriter::money($pis['cents']),
                $cofins['cst'], SpedWriter::money($cofins['base_cents']), SpedWriter::rate($cofins['rate'], 4), '', '', SpedWriter::money($cofins['cents']), '']);
        }
    }

    /** C175: NFC-e consolidada por CFOP + CST do PIS/COFINS + alíquotas. @param  list<array<string, mixed>>  $lines */
    private static function c175(SpedWriter $w, array $lines): void
    {
        $groups = [];
        foreach ($lines as $l) {
            $pis = $l['pis'] ?? ['cst' => '49', 'base_cents' => 0, 'rate' => '', 'cents' => 0];
            $cofins = $l['cofins'] ?? ['cst' => '49', 'base_cents' => 0, 'rate' => '', 'cents' => 0];
            $key = implode('|', [$l['cfop'], $pis['cst'], $pis['rate'], $cofins['cst'], $cofins['rate']]);
            $g = $groups[$key] ?? ['gross' => 0, 'discount' => 0, 'pis_base' => 0, 'pis' => 0, 'cofins_base' => 0, 'cofins' => 0];
            $g['gross'] += $l['gross_cents'];
            $g['discount'] += $l['discount_cents'];
            $g['pis_base'] += $pis['base_cents'];
            $g['pis'] += $pis['cents'];
            $g['cofins_base'] += $cofins['base_cents'];
            $g['cofins'] += $cofins['cents'];
            $groups[$key] = $g;
        }
        ksort($groups);
        foreach ($groups as $key => $g) {
            [$cfop, $pisCst, $pisRate, $cofinsCst, $cofinsRate] = explode('|', $key);
            $w->add('C175', [$cfop, SpedWriter::money($g['gross']), SpedWriter::money($g['discount']), $pisCst, SpedWriter::money($g['pis_base']), SpedWriter::rate($pisRate, 4), '', '',
                SpedWriter::money($g['pis']), $cofinsCst, SpedWriter::money($g['cofins_base']), SpedWriter::rate($cofinsRate, 4), '', '', SpedWriter::money($g['cofins']), '', '']);
        }
    }

    /** Atividade preponderante (0000.IND_ATIV): 0 industrial, 1 serviços, 2 comércio. */
    private static function activity(Tenant $tenant): string
    {
        $industrial = FiscalEmitter::query()->where('tenant_id', $tenant->id)->where('efd_activity', 0)->exists();

        return $industrial ? '0' : '2';
    }
}
