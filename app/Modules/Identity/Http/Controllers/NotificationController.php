<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class NotificationController
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $page = $user->notifications()->latest()->paginate(20);

        return ApiResponse::success(
            collect($page->items())->map(fn ($n) => [
                'id' => $n->id,
                'type' => $n->type,
                'data' => $n->data,
                'read_at' => $n->read_at?->toIso8601String(),
                'created_at' => $n->created_at?->toIso8601String(),
            ])->all(),
            200,
            ['unread' => $user->unreadNotifications()->count(), 'total' => $page->total()]
        );
    }

    public function markRead(Request $request, string $id): JsonResponse
    {
        abort_unless(Str::isUuid($id), 404);
        $request->user()->notifications()->whereKey($id)->firstOrFail()->markAsRead();

        return ApiResponse::success(['message' => 'Notificação lida.']);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $request->user()->unreadNotifications->markAsRead();

        return ApiResponse::success(['message' => 'Todas as notificações foram marcadas como lidas.']);
    }
}
