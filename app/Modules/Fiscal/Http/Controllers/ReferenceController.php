<?php

namespace App\Modules\Fiscal\Http\Controllers;

use App\Modules\Fiscal\Services\IcmsRateResolver;
use App\Modules\Fiscal\Support\Uf;
use App\Modules\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Consulta às tabelas oficiais (somente leitura, iguais para todas as empresas). */
class ReferenceController
{
    /** NCM de 8 dígitos vigente: por código (prefixo) ou descrição. */
    public function ncms(Request $request): JsonResponse
    {
        $data = $request->validate(['search' => ['required', 'string', 'min:2', 'max:100']]);
        $term = trim($data['search']);
        $digits = preg_replace('/\D/', '', $term);
        $today = now()->toDateString();

        $rows = DB::table('fiscal_ncms')->where('level', 8)->where('valid_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', $today))
            ->when(
                $digits !== '' && $digits === str_replace(['.', ' '], '', $term),
                fn ($q) => $q->where('code', 'like', $digits.'%'),
                fn ($q) => $q->whereRaw("to_tsvector('portuguese', description) @@ plainto_tsquery('portuguese', ?)", [$term]),
            )
            ->orderBy('code')->limit(30)->get(['code', 'description', 'valid_from', 'legal_act']);

        return ApiResponse::success($rows->all());
    }

    public function cfops(Request $request): JsonResponse
    {
        $data = $request->validate(['direction' => ['nullable', Rule::in(['in', 'out'])], 'search' => ['nullable', 'string', 'max:100']]);
        $rows = DB::table('fiscal_cfops')
            ->when($data['direction'] ?? null, fn ($q, $d) => $q->where('direction', $d))
            ->when($data['search'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('code', 'like', $s.'%')->orWhere('description', 'ilike', '%'.$s.'%')))
            ->orderBy('code')->get(['code', 'description', 'direction', 'scope']);

        return ApiResponse::success($rows->all());
    }

    public function csts(Request $request): JsonResponse
    {
        $data = $request->validate(['tax' => ['required', Rule::in(['icms', 'csosn', 'ipi', 'pis_cofins', 'ibs_cbs'])]]);

        return ApiResponse::success(DB::table('fiscal_csts')->where('tax', $data['tax'])->orderBy('code')->get(['code', 'description', 'direction'])->all());
    }

    public function municipalities(Request $request): JsonResponse
    {
        $data = $request->validate(['uf' => ['required', Rule::in(Uf::all())], 'search' => ['nullable', 'string', 'max:100']]);
        $rows = DB::table('ibge_municipalities')->where('uf', $data['uf'])
            ->when($data['search'] ?? null, fn ($q, $s) => $q->where('name', 'ilike', '%'.$s.'%'))
            ->orderBy('name')->get(['code', 'name', 'uf']);

        return ApiResponse::success($rows->all());
    }

    /** Alíquota de ICMS aplicável entre duas UFs na data (interna, interestadual ou 4% de importados). */
    public function icmsRate(Request $request, IcmsRateResolver $resolver): JsonResponse
    {
        $data = $request->validate([
            'origin' => ['required', Rule::in(Uf::all())],
            'destination' => ['required', Rule::in(Uf::all())],
            'date' => ['nullable', 'date'],
            'product_origin' => ['nullable', 'integer', 'between:0,8'],
        ]);
        $rate = $resolver->resolve($data['origin'], $data['destination'], Carbon::parse($data['date'] ?? now()), (int) ($data['product_origin'] ?? 0));

        return ApiResponse::success($rate);
    }

    /** Situação das tabelas: o que foi importado e quando. */
    public function imports(): JsonResponse
    {
        $rows = DB::table('fiscal_reference_imports')->orderByDesc('imported_at')->get()->unique('dataset')->values();

        return ApiResponse::success($rows->all());
    }
}
