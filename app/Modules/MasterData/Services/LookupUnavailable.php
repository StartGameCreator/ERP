<?php

namespace App\Modules\MasterData\Services;

use App\Modules\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/** Serviço externo de consulta fora do ar: o cadastro manual continua funcionando. */
class LookupUnavailable extends RuntimeException
{
    public function render(): JsonResponse
    {
        return ApiResponse::error('LOOKUP_UNAVAILABLE', $this->getMessage(), 503);
    }
}
