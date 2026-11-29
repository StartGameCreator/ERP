<?php

namespace App\Modules\Fiscal\Services;

use App\Modules\Audit\Services\AuditService;
use App\Modules\Finance\Models\Title;
use App\Modules\Finance\Services\FinanceDefaults;
use App\Modules\Finance\Services\TitleService;
use App\Modules\Fiscal\Services\Assessments\IcmsAssessment;
use App\Modules\Fiscal\Services\Assessments\IpiAssessment;
use App\Modules\Fiscal\Services\Assessments\IrpjCsllAssessment;
use App\Modules\Fiscal\Services\Assessments\IssAssessment;
use App\Modules\Fiscal\Services\Assessments\PisCofinsAssessment;
use App\Modules\Fiscal\Services\Assessments\SimplesAssessment;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Apurações mensais/trimestrais (Fase 9.6).
 *
 * Cada regime gera, para um mês, uma lista de apurações:
 *   Simples → DAS · MEI → DAS-MEI · Presumido → ICMS por filial, PIS/COFINS cumulativo e, no mês que fecha o trimestre,
 *   IRPJ/CSLL · Real → ICMS e IPI por filial, PIS/COFINS não cumulativo e IRPJ/CSLL (trimestral ou estimativa mensal).
 * Prévia: calculada na hora (nada gravado). Fechar (uma apuração por vez): grava o resultado com a memória de cálculo,
 * gera um título a pagar por guia e trava o mês. Reabrir: motivo obrigatório, guia não paga, auditoria.
 */
class AssessmentService
{
    public function __construct(private FiscalProfileService $profiles, private TitleService $titles) {}

    /** @return array{regime: string, period: string, assessments: list<array<string, mixed>>} */
    public function preview(Tenant $tenant, Carbon $period): array
    {
        $period = $period->copy()->startOfMonth();
        $profile = $this->profiles->current($tenant->id, $period);
        if ($profile === null) {
            throw ValidationException::withMessages(['period' => 'Defina o regime tributário da empresa vigente em '.$period->format('m/Y').'.']);
        }
        $items = match ($profile->regime) {
            'simples' => [SimplesAssessment::simples($tenant, $period, $profile->simples_annexes ?? [])],
            'mei' => [SimplesAssessment::mei($tenant, $period)],
            'presumido' => $this->presumido($tenant, $period),
            default => $this->real($tenant, $period, $profile->irpj_period, $profile->estimate_method),
        };

        return [
            'regime' => $profile->regime,
            'period' => $period->format('Y-m'),
            'assessments' => array_map(fn ($item) => $item + ['closed' => $this->closedInfo($tenant->id, $item, $period)], $items),
        ];
    }

    /** Fecha uma apuração do mês (por tipo e, no ICMS, por filial). */
    public function close(Tenant $tenant, Carbon $period, string $kind, ?string $branchId = null): array
    {
        $period = $period->copy()->startOfMonth();
        if ($period->greaterThanOrEqualTo(now()->startOfMonth())) {
            throw ValidationException::withMessages(['period' => 'Só é possível fechar um mês encerrado.']);
        }
        $preview = $this->preview($tenant, $period);
        $item = collect($preview['assessments'])->first(fn ($a) => $a['kind'] === $kind && ($a['branch']['id'] ?? null) === $branchId);
        if ($item === null) {
            throw ValidationException::withMessages(['kind' => 'Esta apuração não existe para o regime e o mês escolhidos.']);
        }
        if ($item['closed'] !== null) {
            throw ValidationException::withMessages(['period' => 'Este mês já foi fechado.']);
        }
        if ($item['errors'] !== []) {
            throw ValidationException::withMessages(['period' => $item['errors']]);
        }

        DB::transaction(function () use ($tenant, $period, $item) {
            $titleIds = [];
            if (in_array('financeiro', $tenant->modules ?? [], true)) {
                foreach ($item['guides'] as $guide) {
                    $titleIds[] = $this->titles->create([
                        'tenant_id' => $tenant->id, 'branch_id' => $item['branch']['id'] ?? null, 'kind' => 'payable',
                        'category_id' => FinanceDefaults::categoryId($tenant->id, 'taxes'),
                        'description' => self::titleDescription($item, $guide, $period),
                        'due_date' => $guide['due_date'], 'amount_cents' => $guide['amount_cents'],
                    ])->id;
                }
            }
            $stored = $item;
            unset($stored['closed']);
            DB::table('tax_assessments')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'kind' => $item['kind'], 'branch_id' => $item['branch']['id'] ?? null,
                'period' => self::storedPeriod($item, $period), 'status' => 'closed', 'result' => json_encode($stored + ['title_ids' => $titleIds]),
                'amount_cents' => $item['amount_cents'], 'due_date' => $item['due_date'], 'title_id' => $titleIds[0] ?? null,
                'closed_by' => Auth::id(), 'closed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return $this->preview($tenant, $period);
    }

    public function reopen(Tenant $tenant, string $assessmentId, string $reason): void
    {
        $row = DB::table('tax_assessments')->where('tenant_id', $tenant->id)->where('id', $assessmentId)->where('status', 'closed')->first();
        if ($row === null) {
            throw ValidationException::withMessages(['assessment' => 'Apuração fechada não encontrada.']);
        }
        DB::transaction(function () use ($row, $reason) {
            $titleIds = json_decode((string) $row->result, true)['title_ids'] ?? array_filter([$row->title_id]);
            $titles = Title::query()->whereIn('id', $titleIds)->get();
            if ($titles->contains(fn (Title $t) => in_array($t->status, ['paid', 'partial'], true))) {
                throw ValidationException::withMessages(['assessment' => 'A guia desta apuração já foi paga (total ou parcialmente): estorne a baixa antes de reabrir.']);
            }
            $titles->each(fn (Title $t) => $this->titles->cancel($t));
            DB::table('tax_assessments')->where('id', $row->id)->update([
                'status' => 'reopened', 'reopened_by' => Auth::id(), 'reopened_at' => now(), 'reopen_reason' => $reason, 'updated_at' => now(),
            ]);
            AuditService::record('tax_assessment.reopened', null, [], ['id' => $row->id, 'kind' => $row->kind, 'period' => $row->period, 'reason' => $reason]);
        });
    }

    /** Impede mexer em mês com apuração fechada (faturar, devolver, dar entrada). O IRPJ/CSLL trava o trimestre. */
    public static function ensureOpen(string $tenantId, Carbon $date): void
    {
        $month = $date->copy()->startOfMonth();
        $quarterStart = $month->copy()->subMonths(($month->month - 1) % 3);
        $closed = DB::table('tax_assessments')->where('tenant_id', $tenantId)->where('status', 'closed')
            ->where(fn ($q) => $q->where('period', $month->toDateString())
                ->orWhere(fn ($w) => $w->where('kind', 'irpj_csll')->where('period', $quarterStart->toDateString())))
            ->exists();
        if ($closed) {
            throw ValidationException::withMessages(['period' => 'O mês '.$date->format('m/Y').' já foi apurado e fechado. Reabra a apuração para alterar.']);
        }
    }

    /** @return list<array<string, mixed>> */
    private function presumido(Tenant $tenant, Carbon $period): array
    {
        $items = [];
        $branches = Branch::query()->where('tenant_id', $tenant->id)->whereNotNull('uf')->orderByDesc('is_headquarters')->orderBy('name')->get();
        foreach ($branches as $branch) {
            $items[] = IcmsAssessment::compute($tenant->id, $branch, $period);
            if (($iss = IssAssessment::compute($tenant->id, $branch, $period)) !== null) {
                $items[] = $iss;
            }
        }
        $items[] = PisCofinsAssessment::cumulative($tenant->id, $period);
        if (IrpjCsllAssessment::isQuarterEnd($period)) {
            $items[] = IrpjCsllAssessment::presumido($tenant, $period);
        }

        return $items;
    }

    /**
     * Lucro Real: ICMS e IPI por filial, PIS/COFINS não cumulativo e IRPJ/CSLL (trimestral ou estimativa mensal).
     *
     * @return list<array<string, mixed>>
     */
    private function real(Tenant $tenant, Carbon $period, string $irpjPeriod, ?string $estimateMethod): array
    {
        $items = [];
        $branches = Branch::query()->where('tenant_id', $tenant->id)->whereNotNull('uf')->orderByDesc('is_headquarters')->orderBy('name')->get();
        foreach ($branches as $branch) {
            $items[] = IcmsAssessment::compute($tenant->id, $branch, $period);
            if (($ipi = IpiAssessment::compute($tenant->id, $branch, $period)) !== null) {
                $items[] = $ipi;
            }
            if (($iss = IssAssessment::compute($tenant->id, $branch, $period)) !== null) {
                $items[] = $iss;
            }
        }
        $items[] = PisCofinsAssessment::nonCumulative($tenant->id, $period);
        if ($irpjPeriod === 'annual_estimate') {
            $items[] = IrpjCsllAssessment::realEstimate($tenant, $period, $estimateMethod ?? 'revenue');
        } elseif (IrpjCsllAssessment::isQuarterEnd($period)) {
            $items[] = IrpjCsllAssessment::realQuarterly($tenant, $period);
        }

        return $items;
    }

    /** IRPJ/CSLL é guardado pelo 1º mês do trimestre; os demais, pelo mês. */
    private static function storedPeriod(array $item, Carbon $period): string
    {
        return $item['quarter_start'] ?? $period->toDateString();
    }

    /** @return ?array{id: string, closed_at: string, amount_cents: int, title_id: ?string} */
    private function closedInfo(string $tenantId, array $item, Carbon $period): ?array
    {
        $row = DB::table('tax_assessments')->where('tenant_id', $tenantId)->where('kind', $item['kind'])->where('status', 'closed')
            ->where('period', self::storedPeriod($item, $period))
            ->when($item['branch']['id'] ?? null, fn ($q, $b) => $q->where('branch_id', $b), fn ($q) => $q->whereNull('branch_id'))->first();

        return $row ? ['id' => $row->id, 'closed_at' => $row->closed_at, 'amount_cents' => (int) $row->amount_cents, 'title_id' => $row->title_id] : null;
    }

    private static function titleDescription(array $item, array $guide, Carbon $period): string
    {
        return match ($item['kind']) {
            'simples' => 'DAS Simples Nacional '.$period->format('m/Y'),
            'mei' => 'DAS-MEI '.$period->format('m/Y'),
            'irpj_csll' => "{$guide['label']} — ".preg_replace('/^IRPJ\/CSLL( \(Lucro Real\))? — /', '', $item['label']),
            'irpj_csll_estimate' => "{$guide['label']} ".$period->format('m/Y'),
            default => "{$guide['label']} ".$period->format('m/Y').(isset($item['branch']) ? " — {$item['branch']['name']}" : ''),
        };
    }
}
