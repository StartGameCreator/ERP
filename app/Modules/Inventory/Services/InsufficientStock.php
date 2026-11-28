<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/** Saldo insuficiente na filial (a empresa não permite estoque negativo). */
class InsufficientStock extends RuntimeException
{
    public function __construct(public readonly string $productId, public readonly string $productName, public readonly string $available, public readonly string $requested)
    {
        parent::__construct(sprintf('Saldo insuficiente de "%s": disponível %s, necessário %s.', $productName, self::fmt($available), self::fmt($requested)));
    }

    private static function fmt(string $qty): string
    {
        return rtrim(rtrim(number_format((float) $qty, 3, ',', '.'), '0'), ',');
    }

    public function render(): JsonResponse
    {
        return ApiResponse::error('INSUFFICIENT_STOCK', $this->getMessage(), 422, [
            'product_id' => $this->productId, 'available' => $this->available, 'requested' => $this->requested,
        ]);
    }
}
