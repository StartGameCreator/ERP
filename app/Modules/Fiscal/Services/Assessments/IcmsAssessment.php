<?php

namespace App\Modules\Fiscal\Services\Assessments;

use App\Modules\Tenants\Models\Branch;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Apuração mensal do ICMS por estabelecimento (filial / IE) — Presumido e Real.
 *
 * ICMS próprio a recolher = débitos (saídas do mês) − créditos (entradas do mês + estorno das devoluções de venda)
 * − saldo credor do mês anterior. Se negativo, vira saldo credor para o mês seguinte.
 * À parte, sem compensar com créditos: FCP próprio; ICMS-ST e FCP-ST retidos (por UF de destino); DIFAL e FCP do
 * destino pagos pelo remetente (por UF de destino, via GNRE quando for outro estado).
 * CIAP: ICMS de cada bem do ativo imobilizado (entrada com tipo SPED 08) em 48 parcelas mensais desde o mês da entrada,
 * × coeficiente do mês (saídas tributadas ÷ saídas totais) — LC 87/1996, art. 20, §5º.
 */
final class IcmsAssessment
{
    /** @return array<string, mixed> */
    public static function compute(string $tenantId, Branch $branch, Carbon $period): array
    {
        [$from, $to] = [$period->copy()->startOfMonth(), $period->copy()->endOfMonth()];
        $uf = $branch->uf;
        $rows = DB::table('document_taxes as t')->join('sales_orders as o', 'o.id', '=', 't.document_id')->join('people as c', 'c.id', '=', 'o.customer_id')
            ->where('t.document_type', 'sales_order')->where('o.tenant_id', $tenantId)->where('o.branch_id', $branch->id)->where('o.status', 'invoiced')
            ->whereBetween('o.invoiced_at', [$from, $to])->whereIn('t.tax', ['icms', 'fcp', 'icms_st', 'fcp_st', 'difal', 'difal_fcp'])
            ->select('t.item_id', 't.tax', 't.amount_cents', 't.details', DB::raw("case when o.channel = 'pos' then null else c.state end as destination"))->get();

        $debits = (int) $rows->where('tax', 'icms')->sum('amount_cents');
        $fcp = (int) $rows->where('tax', 'fcp')->sum('amount_cents');
        $st = [];
        $difal = [];
        foreach ($rows as $r) {
            $dest = $r->destination ?: $uf;
            if (in_array($r->tax, ['icms_st', 'fcp_st'], true)) {
                $st[$dest] = ($st[$dest] ?? 0) + (int) $r->amount_cents;
            }
            if (in_array($r->tax, ['difal', 'difal_fcp'], true) && (json_decode((string) $r->details, true)['payer'] ?? 'sender') === 'sender') {
                $difal[$dest] = ($difal[$dest] ?? 0) + (int) $r->amount_cents;
            }
        }

        // Créditos: entradas recebidas no mês (créditos já calculados por item na 9.5).
        $inbound = DB::table('inbound_document_items as i')->join('inbound_documents as d', 'd.id', '=', 'i.inbound_document_id')
            ->where('d.tenant_id', $tenantId)->where('d.branch_id', $branch->id)->where('d.status', 'received')->whereBetween('d.received_at', [$from, $to])
            ->sum(DB::raw("coalesce((i.credits->>'icms')::bigint, 0)"));
        // Estorno do débito das devoluções de venda do mês (proporcional à quantidade devolvida).
        $returnsCredit = 0;
        foreach (RevenueQuery::returns($tenantId, $from, $to) as $ret) {
            if ($ret['branch_id'] !== $branch->id) {
                continue;
            }
            $icms = (int) DB::table('document_taxes')->where('item_id', $ret['item_id'])->where('tax', 'icms')->sum('amount_cents');
            $returnsCredit += (int) round($icms * (float) $ret['fraction']);
        }
        $previous = DB::table('tax_assessments')->where('tenant_id', $tenantId)->where('kind', 'icms')->where('branch_id', $branch->id)->where('status', 'closed')
            ->where('period', $period->copy()->subMonth()->startOfMonth()->toDateString())->value('result');
        $previousBalance = (int) (json_decode((string) $previous, true)['details']['credit_balance_next_cents'] ?? 0);

        $ciap = self::ciap($tenantId, $branch->id, $period);
        $credits = (int) $inbound + $returnsCredit + $ciap['credit_cents'];
        $own = $debits - $credits - $previousBalance;
        $due = DueDates::icms($period, $uf)->toDateString();
        $guides = [];
        if ($own > 0) {
            $guides[] = ['code' => "ICMS-{$uf}", 'label' => "ICMS próprio ({$uf})", 'amount_cents' => $own, 'due_date' => $due];
        }
        if ($fcp > 0) {
            $guides[] = ['code' => "FCP-{$uf}", 'label' => "FCP ({$uf})", 'amount_cents' => $fcp, 'due_date' => $due];
        }
        $warnings = [];
        foreach ($st as $dest => $amount) {
            $guides[] = ['code' => $dest === $uf ? "ICMS-ST-{$uf}" : "GNRE-ST-{$dest}", 'label' => "ICMS-ST retido ({$dest})", 'amount_cents' => $amount, 'due_date' => $due];
        }
        foreach ($difal as $dest => $amount) {
            $guides[] = ['code' => "GNRE-DIFAL-{$dest}", 'label' => "DIFAL ({$dest})", 'amount_cents' => $amount, 'due_date' => $due];
        }
        if (collect($st)->keys()->merge(collect($difal)->keys())->contains(fn ($d) => $d !== $uf)) {
            $warnings[] = 'ST e DIFAL para outro estado são recolhidos por GNRE, em regra a cada operação (antes da saída), salvo inscrição no estado de destino. Os valores aqui são o total do mês para conferência.';
        }

        if ($ciap['installments_cents'] > 0 && $ciap['total_outputs_cents'] === 0) {
            $warnings[] = 'Há parcelas do CIAP, mas nenhuma saída no mês: coeficiente zero, sem crédito do ativo neste mês.';
        }

        return [
            'kind' => 'icms', 'label' => "ICMS — {$branch->name} ({$uf})", 'branch' => ['id' => $branch->id, 'name' => $branch->name, 'uf' => $uf],
            'amount_cents' => array_sum(array_column($guides, 'amount_cents')), 'due_date' => $due, 'guides' => $guides, 'errors' => [], 'warnings' => $warnings,
            'details' => [
                'debits_cents' => $debits, 'inbound_credits_cents' => (int) $inbound, 'returns_credits_cents' => $returnsCredit,
                'previous_balance_cents' => $previousBalance, 'ciap' => $ciap, 'ciap_credits_cents' => $ciap['credit_cents'], 'own_due_cents' => max(0, $own), 'credit_balance_next_cents' => max(0, -$own),
                'fcp_cents' => $fcp, 'st_by_uf' => $st, 'difal_by_uf' => $difal,
            ],
            'legal_act' => 'LC 87/1996, arts. 19 a 26 (não cumulatividade); RCTE-GO / RICMS-DF (prazos a conferir)',
        ];
    }

    /**
     * Parcela do CIAP do mês: soma de 1/48 do ICMS de cada bem que entrou nos últimos 48 meses (incluindo este)
     * × saídas tributadas ÷ saídas totais do estabelecimento no mês.
     *
     * @return array{assets: int, installments_cents: int, taxed_outputs_cents: int, total_outputs_cents: int, coefficient: string, credit_cents: int}
     */
    public static function ciap(string $tenantId, string $branchId, Carbon $period): array
    {
        $first = $period->copy()->startOfMonth()->subMonths(47);
        $assets = DB::table('inbound_document_items as i')->join('inbound_documents as d', 'd.id', '=', 'i.inbound_document_id')
            ->where('d.tenant_id', $tenantId)->where('d.branch_id', $branchId)->where('d.status', 'received')
            ->whereBetween('d.received_at', [$first, $period->copy()->endOfMonth()])
            ->whereRaw("coalesce((i.credits->>'icms_ciap')::bigint, 0) > 0")
            ->selectRaw("(i.credits->>'icms_ciap')::bigint as icms")->pluck('icms');
        $installments = (int) round($assets->sum(fn ($icms) => (int) $icms / 48));
        $outputs = DB::table('sales_order_items as i')->join('sales_orders as o', 'o.id', '=', 'i.sales_order_id')
            ->where('o.tenant_id', $tenantId)->where('o.branch_id', $branchId)->where('o.status', 'invoiced')
            ->whereBetween('o.invoiced_at', [$period->copy()->startOfMonth(), $period->copy()->endOfMonth()])
            ->selectRaw("sum(i.total_cents - i.order_discount_cents) as total, sum(case when exists (select 1 from document_taxes t where t.item_id = i.id and t.tax = 'icms' and t.amount_cents > 0) then i.total_cents - i.order_discount_cents else 0 end) as taxed")
            ->first();
        $total = (int) ($outputs->total ?? 0);
        $taxed = (int) ($outputs->taxed ?? 0);
        $coefficient = $total > 0 ? bcdiv((string) $taxed, (string) $total, 6) : '0';

        return ['assets' => $assets->count(), 'installments_cents' => $installments, 'taxed_outputs_cents' => $taxed, 'total_outputs_cents' => $total,
            'coefficient' => $coefficient, 'credit_cents' => (int) round($installments * (float) $coefficient)];
    }
}
