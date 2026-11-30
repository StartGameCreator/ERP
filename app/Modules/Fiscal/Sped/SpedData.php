<?php

namespace App\Modules\Fiscal\Sped;

use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Coleta, para um estabelecimento e um mês, os documentos que vão para os arquivos SPED, já no formato de linha:
 * - saídas: notas próprias (NF-e 55 e NFC-e 65) autorizadas, canceladas ou denegadas, com itens e tributos;
 * - entradas: notas de fornecedores recebidas no mês, com os créditos calculados na entrada (9.5).
 * Guarda os participantes (0150), itens (0200) e unidades (0190) citados, para o bloco 0, e os avisos da coleta.
 */
final class SpedData
{
    /** Situação do documento (tabela 4.1.2): regular, cancelado, denegado. */
    private const COD_SIT = ['authorized' => '00', 'canceled' => '02', 'denied' => '04'];

    /** @var array<string, list<string>> COD_PART → campos do 0150 */
    public array $participants = [];

    /** @var array<string, array<string, ?string>> COD_ITEM → dados do 0200 */
    public array $items = [];

    /** @var array<string, string> UNID → descrição */
    public array $units = [];

    /** @var list<string> */
    public array $warnings = [];

    /** @var list<string> */
    public array $errors = [];

    public Carbon $from;

    public Carbon $to;

    public function __construct(public Tenant $tenant, public Branch $branch, Carbon $period)
    {
        $this->from = $period->copy()->startOfMonth();
        $this->to = $period->copy()->endOfMonth();
    }

    /**
     * Notas próprias do mês. Cada uma: cabeçalho, situação, participante e itens com os tributos por imposto.
     *
     * @return list<array<string, mixed>>
     */
    public function outputs(): array
    {
        $docs = DB::table('fiscal_documents as f')->leftJoin('sales_orders as o', fn ($j) => $j->on('o.id', '=', 'f.source_id')->where('f.source_type', 'sales_order'))
            ->where('f.tenant_id', $this->tenant->id)->where('f.branch_id', $this->branch->id)->whereIn('f.model', [55, 65])->whereBetween('f.issued_at', [$this->from, $this->to])
            ->orderBy('f.model')->orderBy('f.series')->orderBy('f.number')
            ->get(['f.*', 'o.customer_id', 'o.payment_term_id', 'o.channel']);

        $pending = $docs->whereNotIn('status', array_keys(self::COD_SIT));
        if ($pending->isNotEmpty()) {
            $this->warnings[] = "{$pending->count()} nota(s) do mês ainda sem retorno da SEFAZ (assinadas, pendentes ou rejeitadas) não entram no arquivo: ".
                $pending->map(fn ($d) => "{$d->model}/{$d->series}/{$d->number}")->implode(', ').'.';
        }
        $docs = $docs->whereIn('status', array_keys(self::COD_SIT));
        $orderIds = $docs->where('status', 'authorized')->pluck('source_id')->filter()->all();
        $items = DB::table('sales_order_items as i')->join('products as p', 'p.id', '=', 'i.product_id')->leftJoin('units as u', 'u.id', '=', 'p.unit_id')
            ->whereIn('i.sales_order_id', $orderIds)->orderBy('i.position')
            ->get(['i.*', 'p.code as product_code', 'p.name as product_name', 'p.barcode', 'p.ncm', 'p.ex_tipi', 'p.cest', 'p.sped_item_type', 'p.origin', 'p.type as product_type', 'u.code as unit_code', 'u.name as unit_name'])
            ->groupBy('sales_order_id');
        $taxes = DB::table('document_taxes')->where('document_type', 'sales_order')->whereIn('document_id', $orderIds)->get()->groupBy('item_id');

        $this->warnUninvoicedSales($docs->pluck('source_id')->filter()->all());

        return $docs->map(function ($doc) use ($items, $taxes) {
            $lines = [];
            foreach ($items[$doc->source_id] ?? [] as $item) {
                $byTax = ($taxes[$item->id] ?? collect())->keyBy('tax');
                $lines[] = $this->outputLine($item, $byTax);
            }

            return [
                'doc' => $doc, 'cod_sit' => self::COD_SIT[$doc->status], 'model' => (int) $doc->model,
                'participant' => (int) $doc->model === 55 && $doc->status === 'authorized' && $doc->customer_id ? $this->personParticipant($doc->customer_id) : null,
                'lines' => $lines,
            ];
        })->values()->all();
    }

    /**
     * Notas de entrada recebidas no mês (data de entrada = received_at, a mesma da apuração).
     *
     * @return list<array<string, mixed>>
     */
    public function entries(): array
    {
        $docs = DB::table('inbound_documents')->where('tenant_id', $this->tenant->id)->where('branch_id', $this->branch->id)
            ->where('status', 'received')->whereBetween('received_at', [$this->from, $this->to])->orderBy('received_at')->get();
        $items = DB::table('inbound_document_items as i')->leftJoin('products as p', 'p.id', '=', 'i.product_id')->leftJoin('units as u', 'u.id', '=', 'p.unit_id')
            ->whereIn('i.inbound_document_id', $docs->pluck('id'))->orderBy('i.position')
            ->get(['i.*', 'p.code as product_code', 'p.name as product_name', 'p.barcode as product_barcode', 'p.ncm as product_ncm', 'p.ex_tipi', 'p.cest as product_cest',
                'p.sped_item_type', 'u.code as unit_code', 'u.name as unit_name'])
            ->groupBy('inbound_document_id');

        return $docs->map(function ($doc) use ($items) {
            $prefix = $doc->supplier_uf === null ? '3' : ($doc->supplier_uf === $this->branch->uf ? '1' : '2');

            return [
                'doc' => $doc, 'participant' => $this->supplierParticipant($doc),
                'lines' => collect($items[$doc->id] ?? [])->map(fn ($item) => $this->entryLine($item, $prefix))->all(),
            ];
        })->values()->all();
    }

    /**
     * Saldo do estoque do estabelecimento numa data (último saldo de cada produto até o fim do dia) × custo unitário.
     *
     * @return list<array{code: string, unit: string, quantity: string, unit_cost: string, value_cents: int}>
     */
    public function inventory(Carbon $date): array
    {
        $rows = DB::table('stock_movements as m')->join('products as p', 'p.id', '=', 'm.product_id')->leftJoin('units as u', 'u.id', '=', 'p.unit_id')
            ->where('m.tenant_id', $this->tenant->id)->where('m.branch_id', $this->branch->id)->where('m.created_at', '<=', $date->copy()->endOfDay())
            ->whereRaw('m.seq = (select max(x.seq) from stock_movements x where x.branch_id = m.branch_id and x.product_id = m.product_id and x.created_at <= ?)', [$date->copy()->endOfDay()])
            ->orderBy('p.code')
            ->get(['m.balance_after', 'm.unit_cost_cents', 'p.id', 'p.code', 'p.name', 'p.barcode', 'p.ncm', 'p.ex_tipi', 'p.cest', 'p.sped_item_type', 'p.cost_cents', 'u.code as unit_code', 'u.name as unit_name']);
        $out = [];
        foreach ($rows as $row) {
            if (bccomp((string) $row->balance_after, '0', 3) <= 0) {
                continue;
            }
            $unitCost = (int) ($row->unit_cost_cents ?? $row->cost_cents ?? 0);
            if ($unitCost === 0) {
                $this->warnings[] = "Produto {$row->code} sem custo: entra no inventário com valor zero.";
            }
            $unit = $this->unit($row->unit_code, $row->unit_name);
            $this->item($row->code, $row->name, $row->barcode, $unit, $row->sped_item_type, $row->ncm, $row->ex_tipi, $row->cest);
            $quantity = bcadd((string) $row->balance_after, '0', 3);
            $out[] = ['code' => $row->code, 'unit' => $unit, 'quantity' => $quantity, 'unit_cost' => bcdiv((string) $unitCost, '100', 6),
                'value_cents' => (int) round((float) $quantity * $unitCost)];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function outputLine(object $item, Collection $byTax): array
    {
        $icms = $byTax->get('icms');
        $details = json_decode((string) $icms?->details, true) ?? [];
        $taxed = $icms !== null && ! ($details['not_taxed'] ?? false);
        $fcp = (int) ($byTax->get('fcp')?->amount_cents ?? 0);
        $ipi = $byTax->get('ipi');
        $unit = $this->unit($item->unit_code, $item->unit_name);
        $this->item($item->product_code, $item->product_name, $item->barcode, $unit, $item->sped_item_type, $item->ncm, $item->ex_tipi, $item->cest);
        if ($icms === null) {
            $this->warnings[] = "Item {$item->product_code} sem ICMS calculado: informado como CST 41 (não tributada).";
        }
        $difal = $byTax->get('difal');
        $senderPays = $difal && (json_decode((string) $difal->details, true)['payer'] ?? 'sender') === 'sender';

        return [
            'code' => $item->product_code, 'description' => $item->description, 'quantity' => (string) $item->quantity, 'unit' => $unit,
            'gross_cents' => (int) $item->total_cents + (int) $item->discount_cents, 'discount_cents' => (int) $item->discount_cents + (int) $item->order_discount_cents,
            'operation_cents' => (int) $item->total_cents - (int) $item->order_discount_cents + (int) $item->taxes_added_cents,
            'cfop' => (string) $item->cfop, 'cst_icms' => ((int) ($item->origin ?? 0)).($icms?->code ?? '41'),
            // FCP somado ao ICMS e FCP-ST ao ICMS-ST nos campos de valor (Guia Prático da EFD ICMS/IPI — conferir com a UF).
            'icms_base_cents' => $taxed ? (int) $icms->base_cents : 0, 'icms_rate' => $taxed ? (string) $icms->rate : null,
            'icms_cents' => ($taxed ? (int) $icms->amount_cents : 0) + $fcp,
            'reduction_cents' => $taxed && isset($details['reduction_pct']) ? (int) round(((int) $item->total_cents - (int) $item->order_discount_cents) * (float) $details['reduction_pct'] / 100) : 0,
            'st_base_cents' => (int) ($byTax->get('icms_st')?->base_cents ?? 0), 'st_rate' => $byTax->get('icms_st')?->rate,
            'st_cents' => (int) ($byTax->get('icms_st')?->amount_cents ?? 0) + (int) ($byTax->get('fcp_st')?->amount_cents ?? 0),
            'ipi' => $ipi ? ['cst' => $ipi->code, 'base_cents' => (int) $ipi->base_cents, 'rate' => (string) $ipi->rate, 'cents' => (int) $ipi->amount_cents,
                'enq' => json_decode((string) $ipi->details, true)['enquadramento'] ?? '999'] : null,
            'pis' => $this->contribution($byTax->get('pis')), 'cofins' => $this->contribution($byTax->get('cofins')),
            'difal_cents' => $senderPays ? (int) $difal->amount_cents : 0,
            'difal_fcp_cents' => $senderPays ? (int) ($byTax->get('difal_fcp')?->amount_cents ?? 0) : 0,
        ];
    }

    /** @return array<string, mixed> */
    private function entryLine(object $item, string $prefix): array
    {
        $taxes = json_decode((string) $item->taxes, true) ?? [];
        $credits = json_decode((string) $item->credits, true) ?? [];
        $icms = $taxes['icms'] ?? [];
        $origin = (string) ($icms['origin'] ?? '0');
        $isSt = in_array($icms['cst'] ?? null, ['10', '30', '60', '70'], true) || in_array($icms['csosn'] ?? null, ['201', '202', '203', '500'], true) || ($icms['st_amount_cents'] ?? 0) > 0;
        $type = $item->sped_item_type ?? '00';
        // CFOP de entrada pela finalidade do item: revenda, insumo, uso e consumo ou ativo (com ou sem ST).
        $suffix = match (true) {
            $type === '08' => $isSt ? '406' : '551',
            $type === '07' => $isSt ? '407' : '556',
            in_array($type, ['01', '02', '10'], true) => $isSt ? '401' : '101',
            default => $isSt ? '403' : '102',
        };
        if ($item->product_id !== null) {
            $unit = $this->unit($item->unit_code, $item->unit_name);
            $code = $item->product_code;
            $quantity = bcmul((string) $item->quantity, (string) ($item->conversion_factor ?: '1'), 5);
            $this->item($code, $item->product_name, $item->product_barcode, $unit, $item->sped_item_type, $item->product_ncm, $item->ex_tipi, $item->product_cest);
        } else {
            $unit = $this->unit($item->unit, $item->unit);
            $code = 'F'.mb_substr((string) $item->supplier_code, 0, 59);
            $quantity = (string) $item->quantity;
            $this->item($code, $item->description, $item->gtin, $unit, '99', $item->ncm, null, $item->cest);
            $this->warnings[] = "Item \"{$item->description}\" de uma nota de entrada sem produto vinculado: usado o código do fornecedor ({$code}).";
        }
        $icmsCredit = (int) ($credits['icms'] ?? 0);
        $snCredit = isset($icms['csosn']);
        $ipi = $taxes['ipi'] ?? null;
        $ipiCents = (int) ($ipi['amount_cents'] ?? 0);
        $stCents = (int) ($icms['st_amount_cents'] ?? 0) + (int) ($icms['fcp_st_cents'] ?? 0);
        $net = (int) $item->gross_cents - (int) $item->discount_cents;

        return [
            'code' => $code, 'description' => $item->description, 'quantity' => $quantity, 'unit' => $unit,
            'gross_cents' => (int) $item->gross_cents, 'discount_cents' => (int) $item->discount_cents,
            'operation_cents' => $net + (int) $item->freight_cents + (int) $item->insurance_cents + (int) $item->other_cents + $ipiCents + $stCents,
            'cfop' => $prefix.$suffix,
            // Fornecedor do Simples (CSOSN): CST 90 na visão do adquirente.
            'cst_icms' => $origin.($snCredit ? '90' : ($icms['cst'] ?? '90')),
            'icms_base_cents' => $icmsCredit > 0 ? ($snCredit ? $net : (int) ($icms['base_cents'] ?? 0)) : 0,
            'icms_rate' => $icmsCredit > 0 ? (string) ($snCredit ? ($icms['sn_credit_rate'] ?? '') : ($icms['rate'] ?? '')) : null,
            'icms_cents' => $icmsCredit, 'reduction_cents' => 0,
            'st_base_cents' => (int) ($icms['st_base_cents'] ?? 0), 'st_rate' => null, 'st_cents' => $stCents,
            // CST do IPI na entrada = CST da saída do fornecedor − 50 (50 → 00, 99 → 49).
            'ipi' => $ipi ? ['cst' => isset($ipi['cst']) ? str_pad((string) max(0, (int) $ipi['cst'] - 50), 2, '0', STR_PAD_LEFT) : '49',
                'base_cents' => (int) ($ipi['base_cents'] ?? 0), 'rate' => (string) ($ipi['rate'] ?? ''), 'cents' => $ipiCents, 'credit_cents' => (int) ($credits['ipi'] ?? 0), 'enq' => '999'] : null,
            'pis_cofins_base_cents' => (int) ($credits['pis_cofins_base'] ?? 0), 'pis_credit_cents' => (int) ($credits['pis'] ?? 0),
            'cofins_credit_cents' => (int) ($credits['cofins'] ?? 0), 'credit_nature' => $credits['nature'] ?? ($type === '00' ? '01' : '02'),
            'icms_ciap_cents' => (int) ($credits['icms_ciap'] ?? 0),
        ];
    }

    /** @return ?array{cst: string, base_cents: int, rate: string, cents: int, nat_rec: ?string} */
    private function contribution(?object $row): ?array
    {
        return $row ? ['cst' => (string) $row->code, 'base_cents' => (int) $row->base_cents, 'rate' => (string) $row->rate, 'cents' => (int) $row->amount_cents,
            'nat_rec' => json_decode((string) $row->details, true)['nat_rec'] ?? null] : null;
    }

    /** Vendas faturadas no mês, nesta filial, sem nota autorizada: não aparecem na EFD. @param  list<string>  $withDocument */
    private function warnUninvoicedSales(array $withDocument): void
    {
        $count = DB::table('sales_orders')->where('tenant_id', $this->tenant->id)->where('branch_id', $this->branch->id)->where('status', 'invoiced')
            ->whereBetween('invoiced_at', [$this->from, $this->to])->whereNotIn('id', $withDocument)->count();
        if ($count > 0) {
            $this->warnings[] = "{$count} venda(s) faturada(s) no mês sem nota fiscal emitida: ficam fora do arquivo, mas entraram na apuração. Emita as notas ou confira com o contador.";
        }
    }

    private function personParticipant(string $personId): ?string
    {
        $person = DB::table('people')->where('id', $personId)->first();
        if ($person === null) {
            return null;
        }
        $document = SpedWriter::digits($person->document);
        $code = $document !== '' ? $document : 'P'.$person->id;
        if (! isset($this->participants[$code])) {
            if ($person->city_ibge === null) {
                $this->errors[] = "Participante {$person->name}: informe o município (código IBGE) no cadastro.";
            }
            $this->participants[$code] = [$code, mb_substr($person->name, 0, 100), '01058', strlen($document) === 14 ? $document : '', strlen($document) === 11 ? $document : '',
                SpedWriter::digits($person->state_registration), $person->city_ibge, $person->suframa, mb_substr((string) $person->street, 0, 60), mb_substr((string) $person->number, 0, 10),
                mb_substr((string) $person->complement, 0, 60), mb_substr((string) $person->district, 0, 60)];
        }

        return $code;
    }

    private function supplierParticipant(object $doc): string
    {
        if ($doc->supplier_id !== null && ($code = $this->personParticipant($doc->supplier_id)) !== null) {
            return $code;
        }
        $document = SpedWriter::digits($doc->supplier_document);
        if (! isset($this->participants[$document])) {
            $this->errors[] = "Fornecedor {$doc->supplier_name} sem cadastro: cadastre-o (com município) para o registro 0150.";
            $this->participants[$document] = [$document, mb_substr((string) $doc->supplier_name, 0, 100), '01058', strlen($document) === 14 ? $document : '',
                strlen($document) === 11 ? $document : '', '', '', '', '', '', '', ''];
        }

        return $document;
    }

    private function unit(?string $code, ?string $name): string
    {
        $code = mb_substr(trim((string) $code) ?: 'UN', 0, 6);
        $this->units[$code] ??= trim((string) $name) ?: $code;

        return $code;
    }

    private function item(string $code, string $name, ?string $barcode, string $unit, ?string $type, ?string $ncm, ?string $exTipi, ?string $cest): void
    {
        $this->items[$code] ??= ['name' => $name, 'barcode' => in_array($barcode, [null, '', 'SEM GTIN'], true) ? null : $barcode, 'unit' => $unit,
            'type' => $type ?? '00', 'ncm' => $ncm, 'ex_tipi' => $exTipi, 'cest' => $cest];
    }
}
