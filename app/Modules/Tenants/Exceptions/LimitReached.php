<?php

namespace App\Modules\Tenants\Exceptions;

use App\Modules\Shared\Support\ApiResponse;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Limite contratado atingido (empresas por revendedor, filiais ou usuários por empresa). */
class LimitReached extends Exception
{
    public function __construct(public readonly string $resource, public readonly int $limit)
    {
        parent::__construct("Limite de {$resource} atingido ({$limit}). Fale com o seu revendedor para ampliar.");
    }

    public function render(Request $request): JsonResponse
    {
        return ApiResponse::error('LIMIT_REACHED', $this->getMessage(), 422, ['resource' => $this->resource, 'limit' => $this->limit]);
    }
}
