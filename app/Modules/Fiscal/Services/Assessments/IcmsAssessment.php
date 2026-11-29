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
 * CIAP (crédito do ativo em 48 parcelas) e IPI entram com o Lucro Real (9.6C).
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

        $credits = (int) $inbound + $returnsCredit;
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

        return [
            'kind' => 'icms', 'label' => "ICMS — {$branch->name} ({$uf})", 'branch' => ['id' => $branch->id, 'name' => $branch->name, 'uf' => $uf],
            'amount_cents' => array_sum(array_column($guides, 'amount_cents')), 'due_date' => $due, 'guides' => $guides, 'errors' => [], 'warnings' => $warnings,
            'details' => [
                'debits_cents' => $debits, 'inbound_credits_cents' => (int) $inbound, 'returns_credits_cents' => $returnsCredit,
                'previous_balance_cents' => $previousBalance, 'own_due_cents' => max(0, $own), 'credit_balance_next_cents' => max(0, -$own),
                'fcp_cents' => $fcp, 'st_by_uf' => $st, 'difal_by_uf' => $difal,
            ],
            'legal_act' => 'LC 87/1996, arts. 19 a 26 (não cumulatividade); RCTE-GO / RICMS-DF (prazos a conferir)',
        ];
    }
}
