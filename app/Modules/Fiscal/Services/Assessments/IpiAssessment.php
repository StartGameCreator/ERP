<?php

namespace App\Modules\Fiscal\Services\Assessments;

use App\Modules\Tenants\Models\Branch;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Apuração mensal do IPI por estabelecimento (indústria ou equiparado) — Lucro Real e Presumido.
 * IPI a recolher = débitos (saídas) − créditos (entradas de insumos, calculados na 9.5) − estorno das devoluções de
 * venda − saldo credor do mês anterior; saldo negativo passa para o mês seguinte.
 * DARF 5123 (demais produtos — conferir o código do produto da empresa); vencimento dia 25 do mês seguinte
 * (antecipa se não for dia útil). Só aparece para o estabelecimento que tem IPI no período.
 */
final class IpiAssessment
{
    /** @return ?array<string, mixed> nulo quando a filial não tem nenhum movimento de IPI */
    public static function compute(string $tenantId, Branch $branch, Carbon $period): ?array
    {
        [$from, $to] = [$period->copy()->startOfMonth(), $period->copy()->endOfMonth()];
        $debits = (int) DB::table('document_taxes as t')->join('sales_orders as o', 'o.id', '=', 't.document_id')
            ->where('t.document_type', 'sales_order')->where('t.tax', 'ipi')->where('o.tenant_id', $tenantId)->where('o.branch_id', $branch->id)
            ->where('o.status', 'invoiced')->whereBetween('o.invoiced_at', [$from, $to])->sum('t.amount_cents');
        $credits = (int) DB::table('inbound_document_items as i')->join('inbound_documents as d', 'd.id', '=', 'i.inbound_document_id')
            ->where('d.tenant_id', $tenantId)->where('d.branch_id', $branch->id)->where('d.status', 'received')->whereBetween('d.received_at', [$from, $to])
            ->sum(DB::raw("coalesce((i.credits->>'ipi')::bigint, 0)"));
        $returns = 0;
        foreach (RevenueQuery::returns($tenantId, $from, $to) as $ret) {
            if ($ret['branch_id'] === $branch->id) {
                $returns += (int) round((int) DB::table('document_taxes')->where('item_id', $ret['item_id'])->where('tax', 'ipi')->sum('amount_cents') * (float) $ret['fraction']);
            }
        }
        $previous = (int) (json_decode((string) DB::table('tax_assessments')->where('tenant_id', $tenantId)->where('kind', 'ipi')->where('branch_id', $branch->id)
            ->where('status', 'closed')->where('period', $period->copy()->subMonth()->startOfMonth()->toDateString())->value('result'), true)['details']['credit_balance_next_cents'] ?? 0);
        if ($debits === 0 && $credits === 0 && $returns === 0 && $previous === 0) {
            return null;
        }
        $due = DueDates::pisCofins($period)->toDateString();
        $balance = $debits - $credits - $returns - $previous;

        return [
            'kind' => 'ipi', 'label' => "IPI — {$branch->name}", 'branch' => ['id' => $branch->id, 'name' => $branch->name, 'uf' => $branch->uf],
            'amount_cents' => max(0, $balance), 'due_date' => $due,
            'guides' => $balance > 0 ? [['code' => 'DARF 5123', 'label' => 'IPI', 'amount_cents' => $balance, 'due_date' => $due]] : [],
            'errors' => [], 'warnings' => [],
            'details' => ['debits_cents' => $debits, 'credits_cents' => $credits, 'returns_credits_cents' => $returns, 'previous_balance_cents' => $previous,
                'credit_balance_next_cents' => max(0, -$balance)],
            'legal_act' => 'RIPI (Decreto 7.212/2010), arts. 225 a 259; Lei 11.933/2009 (vencimento)',
        ];
    }
}
