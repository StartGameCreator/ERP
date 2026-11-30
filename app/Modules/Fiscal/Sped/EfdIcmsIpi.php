<?php

namespace App\Modules\Fiscal\Sped;

use App\Modules\Fiscal\Models\FiscalEmitter;
use App\Modules\Fiscal\Services\Assessments\DueDates;
use App\Modules\Fiscal\Services\Assessments\IcmsAssessment;
use App\Modules\Fiscal\Services\Assessments\IpiAssessment;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * EFD ICMS/IPI de um estabelecimento (IE) num mês — Guia Prático da EFD ICMS/IPI.
 *
 * Bloco 0: abertura, contador, participantes, unidades e itens. Bloco B: só abertura (ISS no DF fica para a NFS-e).
 * Bloco C: C100 por nota (própria ou de entrada); C101 (DIFAL do remetente); C170 só nas entradas (perfil A/B);
 *   C190 analítico por CST + CFOP + alíquota. Bloco D: sem documentos de transporte.
 * Bloco E: E110 (ICMS próprio, com saldo credor anterior, estorno das devoluções e CIAP via E111), E116 (guia);
 *   E200/E210/E250 por UF com ICMS-ST retido; E300/E310/E316 por UF com DIFAL/FCP do destino;
 *   E500/E510/E520 (IPI) só para indústria ou equiparado.
 * Bloco G: sem os registros do CIAP por bem (aviso); Bloco H: inventário quando pedido; Bloco K: sem movimento.
 * Bloco 1: 1010 com todas as obrigações "N".
 */
final class EfdIcmsIpi
{
    /** @return array{content: string, lines: int, report: array{errors: list<string>, warnings: list<string>, totals: array<string, int>}} */
    public static function generate(Tenant $tenant, Branch $branch, Carbon $period, ?Carbon $inventoryDate = null): array
    {
        $data = new SpedData($tenant, $branch, $period);
        $w = new SpedWriter('icms_ipi');
        $emitter = FiscalEmitter::query()->where('branch_id', $branch->id)->first();
        $profile = $emitter?->efd_profile ?? 'A';
        $industrial = (int) ($emitter?->efd_activity ?? 1) === 0;
        $codes = self::codes($tenant, $branch->uf);
        foreach (['cnpj' => 'CNPJ', 'state_registration' => 'inscrição estadual', 'city_ibge' => 'município (IBGE)', 'uf' => 'UF'] as $field => $label) {
            if (empty($branch->{$field})) {
                $data->errors[] = "Estabelecimento {$branch->name}: informe {$label}.";
            }
        }

        $outputs = $data->outputs();
        $entries = $data->entries();
        $inventory = $inventoryDate ? $data->inventory($inventoryDate) : [];
        $icmsCalc = IcmsAssessment::compute($tenant->id, $branch, $data->from);
        $ipiCalc = $industrial ? IpiAssessment::compute($tenant->id, $branch, $data->from) : null;

        // Bloco 0
        $address = $branch->address ?? [];
        $w->add('0000', [Layouts::ICMS_IPI_VERSION[$data->from->year] ?? end(Layouts::ICMS_IPI_VERSION), '0', SpedWriter::date($data->from), SpedWriter::date($data->to),
            mb_substr($tenant->legal_name, 0, 100), SpedWriter::digits($branch->cnpj), '', $branch->uf, SpedWriter::digits($branch->state_registration), $branch->city_ibge,
            SpedWriter::digits($branch->municipal_registration), '', $profile, $industrial ? '0' : '1']);
        $w->add('0001', ['0']);
        $w->add('0005', [mb_substr((string) ($tenant->trade_name ?: $branch->name), 0, 60), SpedWriter::digits($address['zip'] ?? ''), mb_substr((string) ($address['street'] ?? ''), 0, 60),
            mb_substr((string) ($address['number'] ?? ''), 0, 10), mb_substr((string) ($address['complement'] ?? ''), 0, 60), mb_substr((string) ($address['district'] ?? ''), 0, 60),
            SpedWriter::digits($address['phone'] ?? ''), '', $address['email'] ?? '']);
        SpedCommon::accountant($w, $tenant);
        SpedCommon::references($w, $data);
        $w->closeBlock('0');

        $w->add('B001', ['1']);
        $w->closeBlock('B');

        // Bloco C
        $analytic = ['out' => [], 'in' => []];
        $stByUf = [];
        $difalByUf = [];
        $w->add('C001', [$outputs === [] && $entries === [] ? '1' : '0']);
        foreach ($outputs as $o) {
            $doc = $o['doc'];
            $sums = SpedCommon::sums($o['lines']);
            SpedCommon::c100($w, '1', '0', $o['participant'], $o['model'], $o['cod_sit'], (int) $doc->series, (int) $doc->number, $doc->access_key,
                Carbon::parse($doc->issued_at), Carbon::parse($doc->issued_at), (int) $doc->total_cents, $doc->payment_term_id ? '1' : '0', $sums);
            if ($o['cod_sit'] !== '00') {
                continue;
            }
            $difal = array_sum(array_column($o['lines'], 'difal_cents'));
            $difalFcp = array_sum(array_column($o['lines'], 'difal_fcp_cents'));
            $dest = $doc->channel === 'pos' || $doc->customer_id === null ? $branch->uf : (DB::table('people')->where('id', $doc->customer_id)->value('state') ?: $branch->uf);
            if ($o['model'] === 55 && ($difal + $difalFcp) > 0) {
                $w->add('C101', [SpedWriter::money($difalFcp), SpedWriter::money($difal), '0,00']);
                $difalByUf[$dest]['difal'] = ($difalByUf[$dest]['difal'] ?? 0) + $difal;
                $difalByUf[$dest]['fcp'] = ($difalByUf[$dest]['fcp'] ?? 0) + $difalFcp;
            }
            if ($sums['st'] > 0) {
                $stByUf[$dest] = ($stByUf[$dest] ?? 0) + $sums['st'];
            }
            self::c190($w, $o['lines'], $analytic['out']);
        }
        foreach ($entries as $e) {
            $doc = $e['doc'];
            $sums = SpedCommon::sums($e['lines']) + ['freight' => 0, 'insurance' => 0, 'other' => 0];
            $totals = json_decode((string) $doc->totals, true) ?? [];
            $sums['freight'] = (int) ($totals['freight_cents'] ?? $totals['freight'] ?? 0);
            $sums['insurance'] = (int) ($totals['insurance_cents'] ?? $totals['insurance'] ?? 0);
            $sums['other'] = (int) ($totals['other_cents'] ?? $totals['other'] ?? 0);
            $sums['pis'] = $sums['cofins'] = 0;
            SpedCommon::c100($w, '0', '1', $e['participant'], (int) $doc->model, '00', (int) $doc->series, (int) $doc->number, $doc->access_key,
                Carbon::parse($doc->issued_at), Carbon::parse($doc->received_at), (int) $doc->total_cents, count(json_decode((string) $doc->installments, true) ?? []) > 0 ? '1' : '0', $sums);
            foreach ($e['lines'] as $n => $l) {
                $ipi = $l['ipi'];
                $w->add('C170', [$n + 1, $l['code'], mb_substr((string) $l['description'], 0, 255), SpedWriter::qty($l['quantity']), $l['unit'], SpedWriter::money($l['gross_cents']),
                    SpedWriter::money($l['discount_cents']), '0', $l['cst_icms'], $l['cfop'], '', SpedWriter::money($l['icms_base_cents']), SpedWriter::rate($l['icms_rate']),
                    SpedWriter::money($l['icms_cents']), SpedWriter::money($l['st_base_cents']), SpedWriter::rate($l['st_rate']), SpedWriter::money($l['st_cents']), $ipi ? '0' : '',
                    $ipi['cst'] ?? '', '', $ipi ? SpedWriter::money($ipi['base_cents']) : '', $ipi ? SpedWriter::rate($ipi['rate']) : '', $ipi ? SpedWriter::money($ipi['cents']) : '',
                    ...array_fill(0, 12, ''), '', '']);
            }
            self::c190($w, $e['lines'], $analytic['in']);
        }
        $w->closeBlock('C');

        $w->add('D001', ['1']);
        $w->closeBlock('D');

        // Bloco E — ICMS próprio
        $w->add('E001', ['0']);
        $w->add('E100', [SpedWriter::date($data->from), SpedWriter::date($data->to)]);
        $debits = array_sum(array_column($analytic['out'], 'icms'));
        $credits = array_sum(array_column($analytic['in'], 'icms'));
        $details = $icmsCalc['details'];
        $ciap = (int) $details['ciap_credits_cents'];
        $returns = (int) $details['returns_credits_cents'];
        $previous = (int) $details['previous_balance_cents'];
        $balance = $debits - $credits - $ciap - $returns - $previous;
        $toPay = max(0, $balance);
        $w->add('E110', array_map(fn ($c) => SpedWriter::money($c), [$debits, 0, 0, 0, $credits, 0, $ciap, $returns, $previous, $toPay, 0, $toPay, max(0, -$balance), 0]));
        if ($ciap > 0) {
            if (empty($codes['ciap_adjustment'])) {
                $w->errors[] = "Informe o código de ajuste do CIAP (E111) da UF {$branch->uf} nas configurações do SPED.";
            }
            $w->add('E111', [$codes['ciap_adjustment'] ?? '', 'Crédito do ativo imobilizado (CIAP) — parcela do mês', SpedWriter::money($ciap)]);
        }
        $due = DueDates::icms($data->from, $branch->uf);
        $mesRef = $data->from->format('mY');
        if ($toPay > 0) {
            if (empty($codes['icms_rec'])) {
                $w->errors[] = "Informe o código de receita do ICMS (E116) da UF {$branch->uf} nas configurações do SPED.";
            }
            $w->add('E116', ['000', SpedWriter::money($toPay), SpedWriter::date($due), $codes['icms_rec'] ?? '', '', '', '', '', $mesRef]);
        }
        // ICMS-ST retido, por UF
        ksort($stByUf);
        foreach ($stByUf as $uf => $amount) {
            $ufCodes = self::codes($tenant, $uf);
            $w->add('E200', [$uf, SpedWriter::date($data->from), SpedWriter::date($data->to)]);
            $w->add('E210', ['1', '0,00', '0,00', '0,00', '0,00', '0,00', SpedWriter::money($amount), '0,00', '0,00', SpedWriter::money($amount), '0,00', SpedWriter::money($amount), '0,00', '0,00']);
            if (empty($ufCodes['st_rec'])) {
                $w->errors[] = "Informe o código de receita do ICMS-ST (E250) da UF {$uf} nas configurações do SPED.";
            }
            $w->add('E250', [$uf === $branch->uf ? '002' : '999', SpedWriter::money($amount), SpedWriter::date($due), $ufCodes['st_rec'] ?? '', '', '', '', '', $mesRef]);
        }
        // DIFAL / FCP do destino pagos pelo remetente, por UF
        ksort($difalByUf);
        foreach ($difalByUf as $uf => $v) {
            $ufCodes = self::codes($tenant, $uf);
            [$difal, $fcp] = [(int) ($v['difal'] ?? 0), (int) ($v['fcp'] ?? 0)];
            $w->add('E300', [$uf, SpedWriter::date($data->from), SpedWriter::date($data->to)]);
            $w->add('E310', array_map(fn ($c) => is_string($c) ? $c : SpedWriter::money($c), ['1', 0, $difal, 0, 0, 0, $difal, 0, $difal, 0, 0, 0, $fcp, 0, 0, 0, $fcp, 0, $fcp, 0, 0]));
            if (empty($ufCodes['difal_rec'])) {
                $w->errors[] = "Informe o código de receita do DIFAL (E316) da UF {$uf} nas configurações do SPED.";
            }
            foreach (['000' => $difal, '006' => $fcp] as $codOr => $amount) {
                if ($amount > 0) {
                    $w->add('E316', [$codOr, SpedWriter::money($amount), SpedWriter::date($due), $ufCodes['difal_rec'] ?? '', '', '', '', '', $mesRef]);
                }
            }
        }
        // IPI (indústria ou equiparado)
        if ($industrial) {
            $w->add('E500', ['0', SpedWriter::date($data->from), SpedWriter::date($data->to)]);
            $ipiGroups = self::ipiGroups($outputs, $entries);
            foreach ($ipiGroups as $g) {
                $w->add('E510', [$g['cfop'], $g['cst'], SpedWriter::money($g['operation']), SpedWriter::money($g['base']), SpedWriter::money($g['ipi'])]);
            }
            $deb = array_sum(array_map(fn ($g) => $g['cfop'][0] >= '5' ? $g['ipi'] : 0, $ipiGroups));
            $cred = array_sum(array_map(fn ($g) => $g['cfop'][0] < '5' ? $g['ipi'] : 0, $ipiGroups));
            $prev = (int) ($ipiCalc['details']['previous_balance_cents'] ?? 0);
            $other = (int) ($ipiCalc['details']['returns_credits_cents'] ?? 0);
            $ipiBalance = $deb - $cred - $other - $prev;
            $w->add('E520', array_map(fn ($c) => SpedWriter::money($c), [$prev, $deb, $cred, 0, $other, max(0, -$ipiBalance), max(0, $ipiBalance)]));
        }
        $w->closeBlock('E');

        $w->add('G001', ['1']);
        $w->closeBlock('G');

        // Bloco H — inventário
        if ($inventoryDate !== null && $inventory !== []) {
            $account = $tenant->fiscal_sped['inventory_account'] ?? '';
            if ($account === '') {
                $data->warnings[] = 'Informe a conta contábil do estoque (H010.COD_CTA) nas configurações do SPED: o PVA a exige para quem tem escrituração contábil.';
            }
            $w->add('H001', ['0']);
            $w->add('H005', [SpedWriter::date($inventoryDate), SpedWriter::money(array_sum(array_column($inventory, 'value_cents'))), '01']);
            foreach ($inventory as $row) {
                $w->add('H010', [$row['code'], $row['unit'], SpedWriter::qty($row['quantity'], 3), str_replace('.', ',', $row['unit_cost']), SpedWriter::money($row['value_cents']),
                    '0', '', '', $account, SpedWriter::money($row['value_cents'])]);
            }
        } else {
            $w->add('H001', ['1']);
            if ($inventoryDate !== null) {
                $data->warnings[] = 'Nenhum saldo de estoque na data do inventário: bloco H sem movimento.';
            }
        }
        $w->closeBlock('H');

        $w->add('K001', ['1']);
        $w->closeBlock('K');

        $w->add('1001', ['0']);
        $w->add('1010', array_fill(0, 13, 'N'));
        $w->closeBlock('1');

        $content = $w->finish();

        // Checagens internas: o arquivo deve bater com a apuração do mês.
        if ($details['ciap']['assets'] > 0) {
            $data->warnings[] = 'Há bens no CIAP: o bloco G (controle por bem) ainda não é gerado. O crédito do mês foi lançado no E111; preencha o bloco G no PVA ou com o contador.';
        }
        if ($debits !== (int) $details['debits_cents'] + (int) $details['fcp_cents']) {
            $data->warnings[] = 'Débitos de ICMS do arquivo ('.SpedWriter::money($debits).') diferentes da apuração ('.SpedWriter::money((int) $details['debits_cents'] + (int) $details['fcp_cents']).'): há vendas sem nota autorizada ou notas canceladas depois da apuração.';
        }
        if ($credits !== (int) $details['inbound_credits_cents']) {
            $data->warnings[] = 'Créditos de ICMS das entradas no arquivo diferentes da apuração.';
        }
        if ((int) $details['fcp_cents'] > 0) {
            $data->warnings[] = 'O FCP próprio foi somado ao ICMS (VL_ICMS / E110), como manda o Guia Prático; se a SEFAZ pedir o FCP em separado (ajuste E111 / E116 006), ajuste com o contador.';
        }
        if ($returns > 0) {
            $data->warnings[] = 'Devoluções de venda sem nota de entrada própria: o ICMS foi estornado em E110 (VL_ESTORNOS_DEB). O correto é emitir a nota de devolução (entrada).';
        }

        return ['content' => $content, 'lines' => $w->count(), 'report' => [
            'errors' => array_values(array_unique([...$data->errors, ...$w->errors])),
            'warnings' => array_values(array_unique($data->warnings)),
            'totals' => ['outputs' => count($outputs), 'entries' => count($entries), 'icms_debits_cents' => $debits, 'icms_credits_cents' => $credits,
                'icms_to_pay_cents' => $toPay, 'icms_credit_balance_cents' => max(0, -$balance), 'inventory_cents' => array_sum(array_column($inventory, 'value_cents'))],
        ]];
    }

    /**
     * C190: um por CST + CFOP + alíquota do documento; acumula em $acc para o bloco E.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, array<string, int>>  $acc
     */
    private static function c190(SpedWriter $w, array $lines, array &$acc): void
    {
        $groups = [];
        foreach ($lines as $l) {
            $key = $l['cst_icms'].'|'.$l['cfop'].'|'.SpedWriter::rate($l['icms_rate']);
            $g = $groups[$key] ?? ['operation' => 0, 'icms_base' => 0, 'icms' => 0, 'st_base' => 0, 'st' => 0, 'reduction' => 0, 'ipi' => 0];
            $g['operation'] += $l['operation_cents'];
            $g['icms_base'] += $l['icms_base_cents'];
            $g['icms'] += $l['icms_cents'];
            $g['st_base'] += $l['st_base_cents'];
            $g['st'] += $l['st_cents'];
            $g['reduction'] += $l['reduction_cents'];
            $g['ipi'] += $l['ipi']['cents'] ?? 0;
            $groups[$key] = $g;
        }
        ksort($groups);
        foreach ($groups as $key => $g) {
            [$cst, $cfop, $rate] = explode('|', $key);
            $w->add('C190', [$cst, $cfop, $rate, SpedWriter::money($g['operation']), SpedWriter::money($g['icms_base']), SpedWriter::money($g['icms']),
                SpedWriter::money($g['st_base']), SpedWriter::money($g['st']), SpedWriter::money($g['reduction']), SpedWriter::money($g['ipi']), '']);
            $acc[] = $g;
        }
    }

    /**
     * E510: IPI por CFOP + CST (saídas pelo IPI destacado; entradas pelo IPI creditado).
     *
     * @return list<array{cfop: string, cst: string, operation: int, base: int, ipi: int}>
     */
    private static function ipiGroups(array $outputs, array $entries): array
    {
        $groups = [];
        $add = function (array $l, bool $entry) use (&$groups) {
            if ($l['ipi'] === null) {
                return;
            }
            $key = $l['cfop'].'|'.$l['ipi']['cst'];
            $credited = $entry ? $l['ipi']['credit_cents'] : $l['ipi']['cents'];
            $groups[$key] ??= ['cfop' => $l['cfop'], 'cst' => $l['ipi']['cst'], 'operation' => 0, 'base' => 0, 'ipi' => 0];
            $groups[$key]['operation'] += $l['operation_cents'];
            $groups[$key]['base'] += $credited > 0 ? $l['ipi']['base_cents'] : 0;
            $groups[$key]['ipi'] += $credited;
        };
        foreach ($outputs as $o) {
            if ($o['cod_sit'] === '00') {
                array_map(fn ($l) => $add($l, false), $o['lines']);
            }
        }
        foreach ($entries as $e) {
            array_map(fn ($l) => $add($l, true), $e['lines']);
        }
        ksort($groups);

        return array_values($groups);
    }

    /** Códigos da UF: os da empresa (configurações do SPED) sobre os da plataforma (Data/sped.php). @return array<string, ?string> */
    public static function codes(Tenant $tenant, ?string $uf): array
    {
        $platform = (require __DIR__.'/../Data/sped.php')[$uf] ?? [];

        return array_filter($tenant->fiscal_sped['codes'][$uf] ?? [], fn ($v) => $v !== null && $v !== '') + $platform;
    }
}
