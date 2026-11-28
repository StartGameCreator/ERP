<?php

namespace App\Modules\Audit\Http\Controllers;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditLogController
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'event' => ['nullable', 'string', 'max:100'],
            'user_id' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $user = $request->user();
        $query = AuditLog::query()->orderByDesc('occurred_at');

        // Escopo: administrador da plataforma vê tudo; os demais, só o próprio tenant/revendedor.
        if (! $user->is_platform_admin) {
            if ($user->tenant_id) {
                $query->where('tenant_id', $user->tenant_id);
            } elseif ($user->reseller_id) {
                $query->where('reseller_id', $user->reseller_id);
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        $query
            ->when($data['event'] ?? null, fn ($q, $v) => $q->where('event', $v))
            ->when($data['user_id'] ?? null, fn ($q, $v) => $q->where('user_id', $v))
            ->when($data['from'] ?? null, fn ($q, $v) => $q->where('occurred_at', '>=', $v))
            ->when($data['to'] ?? null, fn ($q, $v) => $q->where('occurred_at', '<=', $v));

        $page = $query->paginate($data['per_page'] ?? 25);

        return ApiResponse::success(
            collect($page->items())->map->toArray()->all(),
            200,
            ['pagination' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ]]
        );
    }
}
