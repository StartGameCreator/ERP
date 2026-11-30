<?php

namespace App\Modules\Fiscal\Services\Assessments;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * PIS/COFINS cumulativo (Lucro Presumido), mensal: soma do PIS e da COFINS calculados nas vendas faturadas do mês
 * (já com o ICMS fora da base, se a empresa usa o Tema 69) − a parte das devoluções de venda do mês.
 * Receitas financeiras não entram no regime cumulativo (Lei 9.718/1998, art. 3º, com a Lei 12.973/2014).
 * DARF 8109 (PIS) e 2172 (COFINS); vencimento dia 25 do mês seguinte (antecipa se não for dia útil).
 */
final class PisCofinsAssessment
{
    /** @return array<string, mixed> */
    public static function cumulative(string $tenantId, Carbon $period): array
    {
        [$from, $to] = [$period->copy()->startOfMonth(), $period->copy()->endOfMonth()];
        $sums = DB::table('document_taxes as t')->join('sales_orders as o', 'o.id', '=', 't.document_id')
            ->where('t.document_type', 'sales_order')->where('o.tenant_id', $tenantId)->where('o.status', 'invoiced')->whereBetween('o.invoiced_at', [$from, $to])
            ->whereIn('t.tax', ['pis', 'cofins'])->groupBy('t.tax')->selectRaw('t.tax, sum(t.amount_cents) as amount, sum(t.base_cents) as base')->get()->keyBy('tax');
        $returns = ['pis' => 0, 'cofins' => 0];
        foreach (RevenueQuery::returns($tenantId, $from, $to) as $ret) {
            foreach (['pis', 'cofins'] as $tax) {
                $amount = (int) DB::table('document_taxes')->where('item_id', $ret['item_id'])->where('tax', $tax)->sum('amount_cents');
                $returns[$tax] += (int) round($amount * (float) $ret['fraction']);
            }
        }
        $pis = max(0, (int) ($sums['pis']->amount ?? 0) - $returns['pis']);
        $cofins = max(0, (int) ($sums['cofins']->amount ?? 0) - $returns['cofins']);
        $due = DueDates::pisCofins($period)->toDateString();
        $revenue = array_sum(array_column(RevenueQuery::lines($tenantId, $from, $to), 'cents'));
        $warnings = [];
        if ($revenue > 0 && ! isset($sums['pis'])) {
            $warnings[] = 'Há vendas no mês sem PIS/COFINS calculado (faturadas sem o módulo fiscal). Confira com o contador.';
        }

        return [
            'kind' => 'pis_cofins', 'label' => 'PIS/COFINS (cumulativo)', 'amount_cents' => $pis + $cofins, 'due_date' => $due,
            'guides' => array_values(array_filter([
                $pis > 0 ? ['code' => 'DARF 8109', 'label' => 'PIS', 'amount_cents' => $pis, 'due_date' => $due] : null,
                $cofins > 0 ? ['code' => 'DARF 2172', 'label' => 'COFINS', 'amount_cents' => $cofins, 'due_date' => $due] : null,
            ])),
            'errors' => [], 'warnings' => $warnings,
            'details' => ['revenue_cents' => $revenue, 'base_cents' => (int) ($sums['pis']->base ?? 0), 'pis_cents' => $pis, 'cofins_cents' => $cofins, 'returns' => $returns],
            'legal_act' => 'Lei 9.718/1998, arts. 2º, 3º e 8º; LC 70/1991; Lei 11.933/2009 (vencimento)',
        ];
    }

    /**
     * PIS/COFINS não cumulativo (Lucro Real), mensal (Leis 10.637/2002 e 10.833/2003).
     * Débitos: PIS/COFINS das vendas faturadas (1,65% / 7,6%). Créditos: entradas recebidas no mês (calculados na 9.5)
     * + devoluções de venda. Rateio proporcional: só a parte dos créditos ligada à receita tributada é aproveitada
     * (receita tributada ÷ receita total do mês). Saldo credor passa para o mês seguinte.
     * DARF 6912 (PIS) e 5856 (COFINS); vencimento dia 25, antecipado se não for dia útil.
     *
     * @return array<string, mixed>
     */
    public static function nonCumulative(string $tenantId, Carbon $period): array
    {
        [$from, $to] = [$period->copy()->startOfMonth(), $period->copy()->endOfMonth()];
        $debits = DB::table('document_taxes as t')->join('sales_orders as o', 'o.id', '=', 't.document_id')
            ->where('t.document_type', 'sales_order')->where('o.tenant_id', $tenantId)->where('o.status', 'invoiced')->whereBetween('o.invoiced_at', [$from, $to])
            ->whereIn('t.tax', ['pis', 'cofins'])->groupBy('t.tax')->selectRaw('t.tax, sum(t.amount_cents) as amount')->pluck('amount', 'tax');
        $inbound = DB::table('inbound_document_items as i')->join('inbound_documents as d', 'd.id', '=', 'i.inbound_document_id')
            ->where('d.tenant_id', $tenantId)->where('d.status', 'received')->whereBetween('d.received_at', [$from, $to])
            ->selectRaw("sum(coalesce((i.credits->>'pis')::bigint, 0)) as pis, sum(coalesce((i.credits->>'cofins')::bigint, 0)) as cofins")->first();
        $returns = ['pis' => 0, 'cofins' => 0];
        foreach (RevenueQuery::returns($tenantId, $from, $to) as $ret) {
            foreach (['pis', 'cofins'] as $tax) {
                $returns[$tax] += (int) round((int) DB::table('document_taxes')->where('item_id', $ret['item_id'])->where('tax', $tax)->sum('amount_cents') * (float) $ret['fraction']);
            }
        }
        // Rateio: receita tributada (itens com PIS) ÷ receita total do mês.
        $revenue = DB::table('sales_order_items as i')->join('sales_orders as o', 'o.id', '=', 'i.sales_order_id')
            ->where('o.tenant_id', $tenantId)->where('o.status', 'invoiced')->whereBetween('o.invoiced_at', [$from, $to])
            ->selectRaw("sum(i.total_cents - i.order_discount_cents) as total, sum(case when exists (select 1 from document_taxes t where t.item_id = i.id and t.tax = 'pis' and t.amount_cents > 0) then i.total_cents - i.order_discount_cents else 0 end) as taxed")
            ->first();
        $total = (int) ($revenue->total ?? 0);
        $share = $total > 0 ? bcdiv((string) (int) $revenue->taxed, (string) $total, 6) : '1';
        $previous = json_decode((string) DB::table('tax_assessments')->where('tenant_id', $tenantId)->where('kind', 'pis_cofins')->where('status', 'closed')
            ->where('period', $period->copy()->subMonth()->startOfMonth()->toDateString())->value('result'), true)['details']['credit_balance_next'] ?? ['pis' => 0, 'cofins' => 0];

        $lines = [];
        foreach (['pis' => 'DARF 6912', 'cofins' => 'DARF 5856'] as $tax => $code) {
            $entryCredits = (int) ($inbound->{$tax} ?? 0);
            $usable = (int) round($entryCredits * (float) $share);
            $balance = (int) ($debits[$tax] ?? 0) - $usable - $returns[$tax] - (int) ($previous[$tax] ?? 0);
            $lines[$tax] = ['debits_cents' => (int) ($debits[$tax] ?? 0), 'entry_credits_cents' => $entryCredits, 'usable_credits_cents' => $usable,
                'lost_credits_cents' => $entryCredits - $usable, 'returns_credits_cents' => $returns[$tax], 'previous_balance_cents' => (int) ($previous[$tax] ?? 0),
                'due_cents' => max(0, $balance), 'credit_balance_next_cents' => max(0, -$balance), 'code' => $code];
        }
        $due = DueDates::pisCofins($period)->toDateString();
        $warnings = bccomp($share, '1', 6) < 0 && ($lines['pis']['lost_credits_cents'] + $lines['cofins']['lost_credits_cents']) > 0
            ? ['Parte dos créditos não foi aproveitada pelo rateio (receitas não tributadas no mês). Créditos ligados a exportação ou suspensão podem ser mantidos: conferir com o contador.']
            : [];

        return [
            'kind' => 'pis_cofins', 'label' => 'PIS/COFINS (não cumulativo)', 'amount_cents' => $lines['pis']['due_cents'] + $lines['cofins']['due_cents'], 'due_date' => $due,
            'guides' => array_values(array_filter(array_map(fn ($tax) => $lines[$tax]['due_cents'] > 0
                ? ['code' => $lines[$tax]['code'], 'label' => strtoupper($tax), 'amount_cents' => $lines[$tax]['due_cents'], 'due_date' => $due] : null, ['pis', 'cofins']))),
            'errors' => [], 'warnings' => $warnings,
            'details' => ['regime' => 'non_cumulative', 'revenue_cents' => $total, 'taxed_share' => $share, 'pis' => $lines['pis'], 'cofins' => $lines['cofins'],
                'credit_balance_next' => ['pis' => $lines['pis']['credit_balance_next_cents'], 'cofins' => $lines['cofins']['credit_balance_next_cents']]],
            'legal_act' => 'Lei 10.637/2002 e Lei 10.833/2003, arts. 2º e 3º; Lei 14.592/2023 (crédito sem ICMS)',
        ];
    }
}
