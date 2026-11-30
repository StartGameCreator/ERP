<?php

namespace App\Modules\MasterData\Http\Controllers;

use App\Modules\MasterData\Rules\BrazilianDocument;
use App\Modules\MasterData\Services\BrasilApi;
use App\Modules\MasterData\Support\Br;
use App\Modules\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/** Preenchimento automático de cadastro por CNPJ ou CEP. */
class LookupController
{
    public function __construct(private BrasilApi $api) {}

    public function cnpj(string $cnpj): JsonResponse
    {
        $digits = (string) Br::digits($cnpj);
        if (! BrazilianDocument::isCnpj($digits)) {
            return ApiResponse::error('INVALID_DOCUMENT', 'CNPJ inválido.', 422);
        }

        $data = $this->api->cnpj($digits);

        return $data ? ApiResponse::success($data) : ApiResponse::error('NOT_FOUND', 'CNPJ não encontrado.', 404);
    }

    public function cep(string $cep): JsonResponse
    {
        $digits = (string) Br::digits($cep);
        if (strlen($digits) !== 8) {
            return ApiResponse::error('INVALID_ZIP', 'CEP deve ter 8 dígitos.', 422);
        }

        $data = $this->api->cep($digits);

        return $data ? ApiResponse::success($data) : ApiResponse::error('NOT_FOUND', 'CEP não encontrado.', 404);
    }
}
