<?php

namespace App\Modules\Fiscal\Services\Assessments;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Receita bruta das vendas faturadas num intervalo, por natureza (revenda, produção própria, serviço) e filial,
 * já descontadas as devoluções de venda do intervalo. Valor = itens menos descontos, sem ST/IPI somados ao total.
 * "st_cents": parte de mercadorias cujo ICMS já foi retido por substituição (CST 60 / CSOSN 500).
 */
final class RevenueQuery
{
    /** @return list<array{nature: string, branch_id: string, cents: int, st_cents: int}> */
    public static function lines(string $tenantId, Carbon $from, Carbon $to): array
    {
        $items = DB::table('sales_order_items as i')->join('sales_orders as o', 'o.id', '=', 'i.sales_order_id')->join('products as p', 'p.id', '=', 'i.product_id')
            ->where('o.tenant_id', $tenantId)->where('o.status', 'invoiced')->whereBetween('o.invoiced_at', [$from, $to])
            ->select('o.branch_id', 'i.total_cents', 'i.order_discount_cents', 'p.type', 'p.sped_item_type',
                DB::raw("exists (select 1 from document_taxes t where t.item_id = i.id and t.tax = 'icms' and t.code in ('60', '500')) as st"))
            ->get();
        $acc = [];
        foreach ($items as $item) {
            $key = self::nature($item->type, $item->sped_item_type).'|'.$item->branch_id;
            $net = (int) $item->total_cents - (int) $item->order_discount_cents;
            $acc[$key]['cents'] = ($acc[$key]['cents'] ?? 0) + $net;
            $acc[$key]['st'] = ($acc[$key]['st'] ?? 0) + ($item->st ? $net : 0);
        }
        foreach (self::returns($tenantId, $from, $to) as $r) {
            $key = self::nature($r['type'], $r['sped_item_type']).'|'.$r['branch_id'];
            $acc[$key]['cents'] = ($acc[$key]['cents'] ?? 0) - $r['revenue_cents'];
            $acc[$key]['st'] ??= 0;
        }
        $out = [];
        foreach ($acc as $key => $v) {
            [$nature, $branch] = explode('|', $key);
            $cents = max(0, $v['cents']);
            $out[] = ['nature' => $nature, 'branch_id' => $branch, 'cents' => $cents, 'st_cents' => min(max(0, $v['st']), $cents)];
        }

        return $out;
    }

    public static function returnsTotal(string $tenantId, Carbon $from, Carbon $to): int
    {
        return array_sum(array_column(self::returns($tenantId, $from, $to), 'revenue_cents'));
    }

    /**
     * Devoluções de venda no intervalo: a parte de receita (sem tributos somados) e a fração devolvida de cada item,
     * usada para estornar ICMS/PIS/COFINS proporcionalmente.
     *
     * @return list<array{item_id: string, branch_id: string, type: string, sped_item_type: ?string, revenue_cents: int, fraction: string}>
     */
    public static function returns(string $tenantId, Carbon $from, Carbon $to): array
    {
        $rows = DB::table('return_items as r')->join('returns as d', 'd.id', '=', 'r.return_id')->join('products as p', 'p.id', '=', 'r.product_id')
            ->join('sales_order_items as i', fn ($j) => $j->on('i.sales_order_id', '=', 'd.sales_order_id')->on('i.product_id', '=', 'r.product_id'))
            ->where('d.tenant_id', $tenantId)->where('d.kind', 'sale')->whereBetween('d.created_at', [$from, $to])
            ->select('i.id as item_id', 'd.branch_id', 'r.quantity as returned', 'r.total_cents', 'p.type', 'p.sped_item_type', 'i.quantity', 'i.total_cents as item_total', 'i.order_discount_cents', 'i.taxes_added_cents')
            ->get();

        return $rows->map(function ($r) {
            $charged = (int) $r->item_total - (int) $r->order_discount_cents + (int) $r->taxes_added_cents;
            $revenue = $charged > 0 ? (int) round($r->total_cents * ((int) $r->item_total - (int) $r->order_discount_cents) / $charged) : 0;

            return ['item_id' => $r->item_id, 'branch_id' => $r->branch_id, 'type' => $r->type, 'sped_item_type' => $r->sped_item_type,
                'revenue_cents' => $revenue, 'fraction' => bccomp((string) $r->quantity, '0', 3) > 0 ? bcdiv((string) $r->returned, (string) $r->quantity, 8) : '0'];
        })->all();
    }

    /** revenda | produção própria (tipo SPED 03/04/05) | serviço */
    public static function nature(string $type, ?string $spedItemType): string
    {
        return $type === 'service' ? 'service' : (in_array($spedItemType, ['03', '04', '05'], true) ? 'production' : 'resale');
    }
}
