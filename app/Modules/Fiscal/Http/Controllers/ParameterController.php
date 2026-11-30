<?php

namespace App\Modules\Fiscal\Http\Controllers;

use App\Modules\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Parâmetros fiscais da plataforma com vigência (ex.: salário mínimo, base do DAS-MEI). */
class ParameterController
{
    public const KEYS = ['minimum_wage' => 'Salário mínimo (centavos)'];

    public function index(): JsonResponse
    {
        return ApiResponse::success(['keys' => self::KEYS, 'values' => DB::table('fiscal_parameters')->orderBy('key')->orderByDesc('valid_from')->get()->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'key' => ['required', Rule::in(array_keys(self::KEYS))],
            'valid_from' => ['required', 'date'],
            'value' => ['required', 'integer', 'min:1'],
            'legal_act' => ['required', 'string', 'max:200'],
        ], ['legal_act.required' => 'Informe a norma (ex.: decreto) que fixou o valor.']);
        DB::table('fiscal_parameters')->updateOrInsert(['key' => $data['key'], 'valid_from' => $data['valid_from']],
            ['value' => $data['value'], 'legal_act' => $data['legal_act'], 'updated_at' => now(), 'created_at' => now()]);

        return $this->index();
    }
}
