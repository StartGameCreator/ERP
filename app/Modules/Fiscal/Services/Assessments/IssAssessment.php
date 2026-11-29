<?php

namespace App\Modules\Fiscal\Services\Assessments;

use App\Modules\Tenants\Models\Branch;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * ISS próprio do mês por estabelecimento (Presumido e Real), uma guia por município de incidência: soma do ISS das
 * vendas de serviço faturadas no mês, menos o ISS retido pelos tomadores (esse é recolhido por eles).
 * No Simples/MEI o ISS está no DAS (SimplesAssessment). Vencimento: dia 10 do mês seguinte (conferir o município).
 */
final class IssAssessment
{
    /** @return ?array<string, mixed> nulo quando a filial não tem serviço com ISS no mês */
    public static function compute(string $tenantId, Branch $branch, Carbon $period): ?array
    {
        [$from, $to] = [$period->copy()->startOfMonth(), $period->copy()->endOfMonth()];
        $rows = DB::table('document_taxes as t')->join('sales_orders as o', 'o.id', '=', 't.document_id')
            ->where('t.document_type', 'sales_order')->where('t.tax', 'iss')->where('o.tenant_id', $tenantId)->where('o.branch_id', $branch->id)
            ->where('o.status', 'invoiced')->whereBetween('o.invoiced_at', [$from, $to])
            ->get(['t.amount_cents', 't.base_cents', 't.details']);
        if ($rows->isEmpty()) {
            return null;
        }
        $byMunicipality = [];
        $withheld = 0;
        foreach ($rows as $r) {
            $details = json_decode((string) $r->details, true) ?? [];
            $municipality = $details['municipality'] ?? $branch->city_ibge;
            $byMunicipality[$municipality] ??= ['base_cents' => 0, 'due_cents' => 0, 'withheld_cents' => 0];
            $byMunicipality[$municipality]['base_cents'] += (int) $r->base_cents;
            if ($details['withheld'] ?? false) {
                $byMunicipality[$municipality]['withheld_cents'] += (int) $r->amount_cents;
                $withheld += (int) $r->amount_cents;
            } else {
                $byMunicipality[$municipality]['due_cents'] += (int) $r->amount_cents;
            }
        }
        $names = DB::table('ibge_municipalities')->whereIn('code', array_keys($byMunicipality))->pluck('name', 'code');
        $due = DueDates::iss($period)->toDateString();
        $guides = [];
        foreach ($byMunicipality as $code => $v) {
            if ($v['due_cents'] > 0) {
                $guides[] = ['code' => "ISS-{$code}", 'label' => 'ISS '.($names[$code] ?? $code), 'amount_cents' => $v['due_cents'], 'due_date' => $due];
            }
        }
        $warnings = count($byMunicipality) > 1 || array_key_first($byMunicipality) !== $branch->city_ibge
            ? ['Há ISS devido a outro município (serviço com incidência no local da prestação): a guia é desse município, com inscrição ou guia avulsa.'] : [];

        return [
            'kind' => 'iss', 'label' => "ISS — {$branch->name}", 'branch' => ['id' => $branch->id, 'name' => $branch->name, 'uf' => $branch->uf],
            'amount_cents' => array_sum(array_column($guides, 'amount_cents')), 'due_date' => $due, 'guides' => $guides, 'errors' => [], 'warnings' => $warnings,
            'details' => ['by_municipality' => $byMunicipality, 'withheld_cents' => $withheld],
            'legal_act' => 'LC 116/2003, arts. 1º a 8º-A; legislação do município (prazo e código da guia a conferir)',
        ];
    }
}
