<?php

namespace App\Modules\Fiscal\Http\Controllers;

use App\Modules\Fiscal\Services\AssessmentService;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * LALUR/LACS (Lucro Real): lucro contábil antes do IR/CSLL, adições, exclusões e saldo inicial da parte B
 * (prejuízo fiscal / base negativa de anos anteriores), lançados pelo contador por mês.
 */
class LalurController
{
    public const KINDS = ['accounting_profit' => 'Lucro (ou prejuízo) contábil antes do IR/CSLL', 'addition' => 'Adição', 'exclusion' => 'Exclusão',
        'part_b_opening' => 'Saldo inicial da parte B (prejuízo fiscal / base negativa a compensar)'];

    public function __construct(private TenantContext $context) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['from' => ['required', 'date_format:Y-m'], 'to' => ['required', 'date_format:Y-m']]);
        $rows = DB::table('lalur_entries')->where('tenant_id', $this->context->tenantId())
            ->whereBetween('period', [$data['from'].'-01', $data['to'].'-01'])->orderBy('period')->orderBy('created_at')
            ->get(['id', 'period', 'kind', 'applies_to', 'description', 'amount_cents', 'legal_basis'])
            ->map(fn ($r) => (array) $r + ['period' => substr($r->period, 0, 7)])->all();

        return ApiResponse::success(['entries' => $rows, 'kinds' => self::KINDS]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'period' => ['required', 'date_format:Y-m'],
            'kind' => ['required', Rule::in(array_keys(self::KINDS))],
            'applies_to' => ['required', Rule::in(['irpj', 'csll', 'both'])],
            'description' => ['required', 'string', 'max:200'],
            'amount_cents' => ['required', 'integer', 'between:-999999999999,999999999999'],
            'legal_basis' => ['nullable', 'string', 'max:200'],
        ]);
        if ($data['kind'] !== 'accounting_profit' && $data['amount_cents'] <= 0) {
            throw ValidationException::withMessages(['amount_cents' => 'Adições, exclusões e saldos da parte B são valores positivos.']);
        }
        $period = Carbon::parse($data['period'].'-01');
        AssessmentService::ensureOpen($this->context->tenantId(), $period);
        $id = (string) Str::uuid();
        DB::table('lalur_entries')->insert(['id' => $id, 'tenant_id' => $this->context->tenantId(), 'period' => $period->toDateString(), 'user_id' => Auth::id(), 'created_at' => now(), 'updated_at' => now()] + $data);

        return ApiResponse::success(['id' => $id], 201);
    }

    public function destroy(string $id): JsonResponse
    {
        $row = DB::table('lalur_entries')->where('tenant_id', $this->context->tenantId())->where('id', $id)->first();
        if ($row === null) {
            abort(404);
        }
        AssessmentService::ensureOpen($this->context->tenantId(), Carbon::parse($row->period));
        DB::table('lalur_entries')->where('id', $id)->delete();

        return ApiResponse::success(null);
    }
}
