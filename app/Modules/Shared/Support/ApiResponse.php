<?php

namespace App\Modules\Shared\Support;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;

/** Envelope padrão das respostas JSON da API. */
class ApiResponse
{
    public static function success(mixed $data = null, int $status = 200, array $meta = []): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $data,
            'meta' => array_merge(self::baseMeta(), $meta),
        ], $status);
    }

    /** Lista paginada: itens já formatados + meta.pagination. */
    public static function paginated(LengthAwarePaginator $page, array $items): JsonResponse
    {
        return self::success($items, 200, ['pagination' => [
            'current_page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'last_page' => $page->lastPage(),
        ]]);
    }

    public static function error(string $code, string $message, int $status, array $details = [], array $headers = []): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error' => ['code' => $code, 'message' => $message, 'details' => $details],
            'meta' => self::baseMeta(),
        ], $status, $headers);
    }

    private static function baseMeta(): array
    {
        return [
            'requestId' => request()->attributes->get('request_id'),
            'version' => 'v1',
        ];
    }
}
