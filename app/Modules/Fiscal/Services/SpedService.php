<?php

namespace App\Modules\Fiscal\Services;

use App\Modules\Audit\Services\AuditService;
use App\Modules\Fiscal\Sped\EfdContribuicoes;
use App\Modules\Fiscal\Sped\EfdIcmsIpi;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Geração dos arquivos SPED (Fase 9.7): EFD ICMS/IPI por estabelecimento e EFD-Contribuições pela empresa.
 * Só Lucro Presumido e Real (Simples e MEI são dispensados, salvo exigência específica da UF).
 * Cada geração fica guardada (texto, hash e relatório das checagens internas); a validação e a assinatura são no PVA.
 */
class SpedService
{
    public function __construct(private FiscalProfileService $profiles) {}

    /** @return array<string, mixed> o arquivo gerado (sem o conteúdo) */
    public function generate(Tenant $tenant, string $kind, Carbon $period, ?string $branchId, ?Carbon $inventoryDate): array
    {
        $period = $period->copy()->startOfMonth();
        if ($period->greaterThan(now()->startOfMonth())) {
            throw ValidationException::withMessages(['period' => 'Escolha um mês que já começou.']);
        }
        $profile = $this->profiles->current($tenant->id, $period);
        if ($profile === null || ! in_array($profile->regime, ['presumido', 'real'], true)) {
            throw ValidationException::withMessages(['period' => 'A EFD é gerada para empresas do Lucro Presumido ou Real. Simples Nacional e MEI são dispensados (salvo exigência da UF).']);
        }
        $branch = null;
        if ($kind === 'icms_ipi') {
            $branch = Branch::query()->where('tenant_id', $tenant->id)->find($branchId);
            if ($branch === null) {
                throw ValidationException::withMessages(['branch_id' => 'Escolha o estabelecimento (a EFD ICMS/IPI é uma por inscrição estadual).']);
            }
            if ($inventoryDate !== null && $inventoryDate->greaterThan($period->copy()->endOfMonth())) {
                throw ValidationException::withMessages(['inventory_date' => 'A data do inventário não pode ser depois do fim do mês do arquivo.']);
            }
        }
        $result = $kind === 'icms_ipi'
            ? EfdIcmsIpi::generate($tenant, $branch, $period, $inventoryDate)
            : EfdContribuicoes::generate($tenant, $period, $profile->regime);
        if (! $period->copy()->endOfMonth()->isPast()) {
            $result['report']['warnings'][] = 'O mês ainda não terminou: o arquivo é só uma prévia.';
        }

        $id = (string) Str::uuid();
        DB::table('sped_files')->insert([
            'id' => $id, 'tenant_id' => $tenant->id, 'kind' => $kind, 'branch_id' => $branch?->id, 'period' => $period->toDateString(),
            'content' => $result['content'], 'hash' => hash('sha256', $result['content']), 'lines' => $result['lines'], 'report' => json_encode($result['report']),
            'user_id' => Auth::id(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        AuditService::record('sped.generated', null, [], ['id' => $id, 'kind' => $kind, 'period' => $period->format('Y-m'), 'branch_id' => $branch?->id]);

        return $this->find($tenant->id, $id);
    }

    /** @return list<array<string, mixed>> */
    public function list(string $tenantId, ?string $kind = null): array
    {
        return DB::table('sped_files as s')->leftJoin('branches as b', 'b.id', '=', 's.branch_id')->where('s.tenant_id', $tenantId)
            ->when($kind, fn ($q, $k) => $q->where('s.kind', $k))->orderByDesc('s.created_at')->limit(100)
            ->get(['s.id', 's.kind', 's.branch_id', 'b.name as branch_name', 's.period', 's.hash', 's.lines', 's.report', 's.created_at'])
            ->map(fn ($r) => self::present($r))->all();
    }

    /** @return array<string, mixed> */
    public function find(string $tenantId, string $id): array
    {
        $row = DB::table('sped_files as s')->leftJoin('branches as b', 'b.id', '=', 's.branch_id')->where('s.tenant_id', $tenantId)->where('s.id', $id)
            ->first(['s.id', 's.kind', 's.branch_id', 'b.name as branch_name', 's.period', 's.hash', 's.lines', 's.report', 's.created_at']);
        if ($row === null) {
            throw ValidationException::withMessages(['id' => 'Arquivo não encontrado.']);
        }

        return self::present($row);
    }

    /** Conteúdo para download: ISO-8859-1 (codificação exigida pelo PVA) e nome no padrão do arquivo. @return array{name: string, content: string} */
    public function download(string $tenantId, string $id): array
    {
        $row = DB::table('sped_files as s')->leftJoin('branches as b', 'b.id', '=', 's.branch_id')->join('tenants as t', 't.id', '=', 's.tenant_id')
            ->where('s.tenant_id', $tenantId)->where('s.id', $id)->first(['s.kind', 's.period', 's.content', 'b.cnpj', 't.tax_id']);
        if ($row === null) {
            throw ValidationException::withMessages(['id' => 'Arquivo não encontrado.']);
        }
        $cnpj = preg_replace('/\D/', '', (string) ($row->cnpj ?: $row->tax_id));
        $prefix = $row->kind === 'icms_ipi' ? 'EFD-ICMS-IPI' : 'EFD-Contribuicoes';

        return ['name' => "{$prefix}_{$cnpj}_".Carbon::parse($row->period)->format('Ym').'.txt',
            'content' => mb_convert_encoding($row->content, 'ISO-8859-1', 'UTF-8')];
    }

    /** @return array<string, mixed> */
    private static function present(object $row): array
    {
        $report = json_decode((string) $row->report, true) ?? [];

        return ['id' => $row->id, 'kind' => $row->kind, 'branch' => $row->branch_id ? ['id' => $row->branch_id, 'name' => $row->branch_name] : null,
            'period' => substr((string) $row->period, 0, 7), 'hash' => $row->hash, 'lines' => (int) $row->lines, 'report' => $report,
            'status' => ($report['errors'] ?? []) === [] ? 'ok' : 'errors', 'created_at' => $row->created_at];
    }
}
