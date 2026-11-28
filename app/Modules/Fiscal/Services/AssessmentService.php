<?php

namespace App\Modules\Fiscal\Services;

use App\Modules\Audit\Services\AuditService;
use App\Modules\Finance\Models\Title;
use App\Modules\Finance\Services\FinanceDefaults;
use App\Modules\Finance\Services\TitleService;
use App\Modules\Fiscal\Support\MeiCalculator;
use App\Modules\Fiscal\Support\SimplesCalculator;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Apurações mensais (Fase 9.6, parte A: Simples Nacional e MEI).
 *
 * - Prévia: calculada na hora, a qualquer momento (nada é gravado).
 * - Fechar: grava o resultado com a memória de cálculo, gera o título a pagar (vencimento dia 20 do mês seguinte,
 *   adiado para segunda-feira se cair em fim de semana) e trava o período (sem novos faturamentos, devoluções ou
 *   entradas nele).
 * - Reabrir: só com motivo e se o título ainda não foi pago; o título é cancelado. Fica na auditoria.
 *
 * Receita bruta do mês = vendas faturadas (valor dos itens menos descontos, sem ST/IPI somados) − devoluções do mês.
 */
class AssessmentService
{
    public function __construct(private FiscalProfileService $profiles, private TitleService $titles) {}

    /** @return array<string, mixed> */
    public function preview(Tenant $tenant, Carbon $period): array
    {
        $period = $period->copy()->startOfMonth();
        $profile = $this->profiles->current($tenant->id, $period);
        if ($profile === null) {
            throw ValidationException::withMessages(['period' => 'Defina o regime tributário da empresa vigente em '.$period->format('m/Y').'.']);
        }
        $result = match ($profile->regime) {
            'simples' => $this->simples($tenant, $period, $profile->simples_annexes ?? []),
            'mei' => $this->mei($tenant, $period),
            default => throw ValidationException::withMessages(['period' => 'A apuração do '.($profile->regime === 'real' ? 'Lucro Real' : 'Lucro Presumido').' chega na próxima parte da etapa 9.6.']),
        };
        $closed = $this->closed($tenant->id, $result['kind'], $period);

        return $result + [
            'period' => $period->format('Y-m'),
            'due_date' => self::dueDate($period)->toDateString(),
            'closed' => $closed ? ['id' => $closed->id, 'closed_at' => $closed->closed_at, 'amount_cents' => (int) $closed->amount_cents, 'title_id' => $closed->title_id] : null,
        ];
    }

    /** Fecha o mês: grava, gera o título a pagar e trava o período. */
    public function close(Tenant $tenant, Carbon $period): array
    {
        $period = $period->copy()->startOfMonth();
        if ($period->greaterThanOrEqualTo(now()->startOfMonth())) {
            throw ValidationException::withMessages(['period' => 'Só é possível fechar um mês encerrado.']);
        }
        $result = $this->preview($tenant, $period);
        if ($result['closed'] !== null) {
            throw ValidationException::withMessages(['period' => 'Este mês já foi fechado.']);
        }
        if ($result['errors'] !== []) {
            throw ValidationException::withMessages(['period' => $result['errors']]);
        }

        return DB::transaction(function () use ($tenant, $period, $result) {
            $title = null;
            if (in_array('financeiro', $tenant->modules ?? [], true) && $result['amount_cents'] > 0) {
                $title = $this->titles->create([
                    'tenant_id' => $tenant->id, 'kind' => 'payable', 'category_id' => FinanceDefaults::categoryId($tenant->id, 'taxes'),
                    'description' => ($result['kind'] === 'mei' ? 'DAS-MEI ' : 'DAS Simples Nacional ').$period->format('m/Y'),
                    'due_date' => $result['due_date'], 'amount_cents' => $result['amount_cents'],
                ]);
            }
            $id = (string) Str::uuid();
            DB::table('tax_assessments')->insert([
                'id' => $id, 'tenant_id' => $tenant->id, 'kind' => $result['kind'], 'period' => $period->toDateString(), 'status' => 'closed',
                'result' => json_encode($result), 'amount_cents' => $result['amount_cents'], 'due_date' => $result['due_date'], 'title_id' => $title?->id,
                'closed_by' => Auth::id(), 'closed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);

            return $this->preview($tenant, $period);
        });
    }

    public function reopen(Tenant $tenant, string $assessmentId, string $reason): void
    {
        $row = DB::table('tax_assessments')->where('tenant_id', $tenant->id)->where('id', $assessmentId)->where('status', 'closed')->first();
        if ($row === null) {
            throw ValidationException::withMessages(['assessment' => 'Apuração fechada não encontrada.']);
        }
        DB::transaction(function () use ($row, $reason) {
            if ($row->title_id !== null) {
                $title = Title::query()->find($row->title_id);
                if ($title !== null && in_array($title->status, ['paid', 'partial'], true)) {
                    throw ValidationException::withMessages(['assessment' => 'A guia desta apuração já foi paga (total ou parcialmente): estorne a baixa antes de reabrir.']);
                }
                if ($title !== null) {
                    $this->titles->cancel($title);
                }
            }
            DB::table('tax_assessments')->where('id', $row->id)->update([
                'status' => 'reopened', 'reopened_by' => Auth::id(), 'reopened_at' => now(), 'reopen_reason' => $reason, 'updated_at' => now(),
            ]);
            AuditService::record('tax_assessment.reopened', null, [], ['id' => $row->id, 'kind' => $row->kind, 'period' => $row->period, 'reason' => $reason]);
        });
    }

    /** Impede mexer em mês já apurado e fechado (faturar, devolver, dar entrada). */
    public static function ensureOpen(string $tenantId, Carbon $date): void
    {
        $closed = DB::table('tax_assessments')->where('tenant_id', $tenantId)->where('status', 'closed')
            ->where('period', $date->copy()->startOfMonth()->toDateString())->exists();
        if ($closed) {
            throw ValidationException::withMessages(['period' => 'O mês '.$date->format('m/Y').' já foi apurado e fechado. Reabra a apuração para alterar.']);
        }
    }

    /** @return array<string, mixed> */
    private function simples(Tenant $tenant, Carbon $period, array $annexes): array
    {
        $calculator = new SimplesCalculator;
        $history = $this->history($tenant->id, $period);
        $payroll = (int) DB::table('simples_monthly_inputs')->where('tenant_id', $tenant->id)
            ->whereBetween('period', [$period->copy()->subMonths(12)->toDateString(), $period->copy()->subMonth()->toDateString()])->sum('payroll_cents');
        $month = $this->monthRevenue($tenant->id, $period);
        $monthTotal = array_sum(array_column($month['lines'], 'cents')) + $this->external($tenant->id, $period);

        // RBT12: soma dos 12 meses anteriores; com menos de 12 meses de atividade, a média × 12 (art. 18, §2º);
        // no mês de início, a receita do próprio mês × 12.
        $active = $history['months_active'];
        $rbt12 = match (true) {
            $active >= 12 => $history['sum'],
            $active > 0 => intdiv($history['sum'] * 12, $active),
            default => $monthTotal * 12,
        };
        $service = $calculator->serviceAnnex($annexes, $payroll, $rbt12);
        $revenues = [];
        $warnings = [];
        foreach ($month['lines'] as $line) {
            $annex = $line['annex'] === 'services' ? $service['annex'] : $line['annex'];
            if ($annexes !== [] && ! in_array($annex, $annexes, true)) {
                $warnings[] = "Há receita do Anexo {$annex}, mas o perfil fiscal não informa esse anexo. Confira o enquadramento.";
            }
            $revenues[] = ['annex' => $annex, 'cents' => $line['cents'], 'st_substituted_cents' => $line['st_cents']];
        }
        $external = $this->external($tenant->id, $period);
        if ($external > 0) {
            $revenues[] = ['annex' => $annexes[0] ?? 'I', 'cents' => $external, 'st_substituted_cents' => 0];
            $warnings[] = 'Inclui receita informada manualmente para o mês (fora do sistema), no Anexo '.($annexes[0] ?? 'I').'.';
        }
        $calc = $calculator->compute($rbt12, $revenues);

        return [
            'kind' => 'simples', 'regime' => 'simples', 'amount_cents' => $calc['das_cents'],
            'rbt12_cents' => $rbt12, 'rbt12_method' => $active >= 12 ? 'sum' : ($active > 0 ? "average_{$active}_months" : 'first_month'),
            'history' => $history['months'], 'payroll12_cents' => $payroll, 'r_factor' => $service['r_factor'],
            'revenue_cents' => $calc['revenue_cents'], 'returns_cents' => $month['returns_cents'], 'annexes' => $calc['annexes'],
            'warnings' => array_values(array_unique([...$calc['warnings'], ...$warnings])), 'errors' => [],
            'legal_act' => 'LC 123/2006, arts. 18 e 21; Anexos I a V (LC 155/2016)',
        ];
    }

    /** @return array<string, mixed> */
    private function mei(Tenant $tenant, Carbon $period): array
    {
        $wage = DB::table('fiscal_parameters')->where('key', 'minimum_wage')->where('valid_from', '<=', $period->toDateString())->orderByDesc('valid_from')->first();
        $errors = [];
        if ($wage === null || Carbon::parse($wage->valid_from)->year !== $period->year) {
            $errors[] = 'Salário mínimo de '.$period->year.' não cadastrado (base do DAS-MEI). A plataforma precisa informá-lo em Regras fiscais → Parâmetros.';
        }
        $month = $this->monthRevenue($tenant->id, $period);
        $goods = collect($month['lines'])->contains(fn ($l) => $l['annex'] !== 'services' && $l['cents'] > 0);
        $services = collect($month['lines'])->contains(fn ($l) => $l['annex'] === 'services' && $l['cents'] > 0);
        $yearStart = $period->copy()->startOfYear();
        $yearRevenue = 0;
        $first = null;
        for ($m = $yearStart->copy(); $m->lessThanOrEqualTo($period); $m->addMonth()) {
            $value = array_sum(array_column($this->monthRevenue($tenant->id, $m)['lines'], 'cents')) + $this->external($tenant->id, $m);
            $yearRevenue += $value;
            $first ??= $value > 0 ? $m->copy() : null;
        }
        // Ano de início = primeiro mês com receita neste ano sem receita no ano anterior.
        $hadPreviousYear = $this->history($tenant->id, $yearStart)['months_active'] > 0;
        $months = $hadPreviousYear || $first === null ? 12 : 12 - $first->month + 1;
        $calc = MeiCalculator::compute($wage?->value ?? 0, ['goods' => $goods || ! $services, 'services' => $services], $yearRevenue, $months);

        return ['kind' => 'mei', 'regime' => 'mei', 'amount_cents' => $errors === [] ? $calc['das_cents'] : 0, 'revenue_cents' => array_sum(array_column($month['lines'], 'cents')),
            'returns_cents' => $month['returns_cents'], 'errors' => $errors, 'warnings' => $calc['warnings']] + $calc;
    }

    /**
     * Receita do mês por anexo (mercadoria de revenda I, produção própria II, serviço) e a parte com ICMS-ST já retido.
     *
     * @return array{lines: list<array{annex: string, cents: int, st_cents: int}>, returns_cents: int}
     */
    private function monthRevenue(string $tenantId, Carbon $month): array
    {
        [$from, $to] = [$month->copy()->startOfMonth(), $month->copy()->endOfMonth()];
        $items = DB::table('sales_order_items as i')->join('sales_orders as o', 'o.id', '=', 'i.sales_order_id')->join('products as p', 'p.id', '=', 'i.product_id')
            ->where('o.tenant_id', $tenantId)->where('o.status', 'invoiced')->whereBetween('o.invoiced_at', [$from, $to])
            ->select('i.id', 'i.total_cents', 'i.order_discount_cents', 'p.type', 'p.sped_item_type',
                DB::raw("exists (select 1 from document_taxes t where t.item_id = i.id and t.tax = 'icms' and t.code in ('60', '500')) as st"))
            ->get();
        $lines = [];
        foreach ($items as $item) {
            $annex = $item->type === 'service' ? 'services' : (in_array($item->sped_item_type, ['03', '04', '05'], true) ? 'II' : 'I');
            $net = (int) $item->total_cents - (int) $item->order_discount_cents;
            $lines[$annex]['cents'] = ($lines[$annex]['cents'] ?? 0) + $net;
            $lines[$annex]['st_cents'] = ($lines[$annex]['st_cents'] ?? 0) + ($item->st ? $net : 0);
        }
        // Devoluções de venda do mês reduzem a receita (pelo valor sem os tributos somados ao total).
        $returns = DB::table('return_items as r')->join('returns as d', 'd.id', '=', 'r.return_id')->join('products as p', 'p.id', '=', 'r.product_id')
            ->join('sales_order_items as i', fn ($j) => $j->on('i.sales_order_id', '=', 'd.sales_order_id')->on('i.product_id', '=', 'r.product_id'))
            ->where('d.tenant_id', $tenantId)->where('d.kind', 'sale')->whereBetween('d.created_at', [$from, $to])
            ->select('r.total_cents', 'p.type', 'p.sped_item_type', 'i.total_cents as item_total', 'i.order_discount_cents', 'i.taxes_added_cents')->get();
        $returned = 0;
        foreach ($returns as $r) {
            $charged = (int) $r->item_total - (int) $r->order_discount_cents + (int) $r->taxes_added_cents;
            $revenuePart = $charged > 0 ? (int) round($r->total_cents * ((int) $r->item_total - (int) $r->order_discount_cents) / $charged) : 0;
            $annex = $r->type === 'service' ? 'services' : (in_array($r->sped_item_type, ['03', '04', '05'], true) ? 'II' : 'I');
            $lines[$annex]['cents'] = ($lines[$annex]['cents'] ?? 0) - $revenuePart;
            $lines[$annex]['st_cents'] ??= 0;
            $returned += $revenuePart;
        }
        $out = [];
        foreach ($lines as $annex => $values) {
            $out[] = ['annex' => $annex, 'cents' => max(0, $values['cents']), 'st_cents' => min(max(0, $values['st_cents']), max(0, $values['cents']))];
        }

        return ['lines' => $out, 'returns_cents' => $returned];
    }

    private function external(string $tenantId, Carbon $month): int
    {
        return (int) DB::table('simples_monthly_inputs')->where('tenant_id', $tenantId)->where('period', $month->copy()->startOfMonth()->toDateString())->value('external_revenue_cents');
    }

    /** Receita dos 12 meses anteriores e quantos deles já com atividade. @return array{sum: int, months_active: int, months: list<array{period: string, cents: int}>} */
    private function history(string $tenantId, Carbon $period): array
    {
        $months = [];
        $started = false;
        $active = 0;
        $sum = 0;
        for ($i = 12; $i >= 1; $i--) {
            $m = $period->copy()->subMonths($i);
            $value = array_sum(array_column($this->monthRevenue($tenantId, $m)['lines'], 'cents')) + $this->external($tenantId, $m);
            $started = $started || $value > 0;
            $active += $started ? 1 : 0;
            $sum += $value;
            $months[] = ['period' => $m->format('Y-m'), 'cents' => $value];
        }

        return ['sum' => $sum, 'months_active' => $active, 'months' => $months];
    }

    private function closed(string $tenantId, string $kind, Carbon $period): ?object
    {
        return DB::table('tax_assessments')->where('tenant_id', $tenantId)->where('kind', $kind)->where('period', $period->toDateString())->where('status', 'closed')->first();
    }

    /** Dia 20 do mês seguinte; sábado/domingo passam para segunda (feriados: conferir). */
    public static function dueDate(Carbon $period): Carbon
    {
        $due = $period->copy()->addMonth()->day(20);
        while ($due->isWeekend()) {
            $due->addDay();
        }

        return $due;
    }
}
