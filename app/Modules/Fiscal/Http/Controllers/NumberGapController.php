<?php

namespace App\Modules\Fiscal\Http\Controllers;

use App\Modules\Fiscal\Services\DocumentEvents;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Números a inutilizar (pulados ou de notas rejeitadas) e as inutilizações feitas na SEFAZ. */
class NumberGapController
{
    public function __construct(private TenantContext $context) {}

    public function index(Request $request): JsonResponse
    {
        $branchId = $request->validate(['branch_id' => ['nullable', 'uuid']])['branch_id'] ?? null;
        $rows = DB::table('fiscal_number_gaps as g')->join('branches as b', 'b.id', '=', 'g.branch_id')->where('g.tenant_id', $this->context->tenantId())
            ->when($branchId, fn ($q, $b) => $q->where('g.branch_id', $b))->orderByRaw("g.status = 'pending' desc")->orderByDesc('g.created_at')->limit(200)
            ->get(['g.id', 'g.branch_id', 'b.name as branch_name', 'g.model', 'g.series', 'g.number_from', 'g.number_to', 'g.reason', 'g.status', 'g.status_message', 'g.protocol', 'g.created_at']);

        return ApiResponse::success($rows->map(fn ($r) => (array) $r)->all());
    }

    public function store(Request $request, DocumentEvents $events): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => ['required', 'uuid'],
            'model' => ['required', Rule::in([55, 65])],
            'series' => ['required', 'integer', 'between:0,999'],
            'number_from' => ['required', 'integer', 'min:1'],
            'number_to' => ['required', 'integer', 'gte:number_from'],
            'justification' => ['required', 'string', 'min:15', 'max:255'],
        ], ['justification.min' => 'A justificativa precisa ter pelo menos 15 caracteres (exigência da SEFAZ).', 'number_to.gte' => 'O número final não pode ser menor que o inicial.']);
        $branch = Branch::findOrFail($data['branch_id']);

        return ApiResponse::success($events->void($branch, (int) $data['model'], (int) $data['series'], (int) $data['number_from'], (int) $data['number_to'], $data['justification']), 201);
    }
}
