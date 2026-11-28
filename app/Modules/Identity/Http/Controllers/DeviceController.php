<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Audit\Services\AuditService;
use App\Modules\Identity\Notifications\SecurityAlert;
use App\Modules\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/** Dispositivos = tokens pessoais (aplicativos). Sessões de navegador: ver SessionController. */
class DeviceController
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $current = $user->currentAccessToken();
        $currentId = $current instanceof PersonalAccessToken ? $current->id : null;

        $devices = $user->tokens()->orderByDesc('created_at')->get()->map(fn ($t) => [
            'id' => $t->id,
            'name' => $t->name,
            'last_used_at' => $t->last_used_at?->toIso8601String(),
            'created_at' => $t->created_at?->toIso8601String(),
            'expires_at' => $t->expires_at?->toIso8601String(),
            'current' => $t->id === $currentId,
        ])->all();

        return ApiResponse::success($devices);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $deleted = $user->tokens()->whereKey($id)->delete();
        abort_if($deleted === 0, 404);
        AuditService::record('auth.device_revoked', $user, [], [], ['token_id' => $id], $user);
        SecurityAlert::notify($user, 'auth.device_revoked', 'Dispositivo desconectado', 'Um dispositivo foi desconectado da sua conta.', $request);

        return ApiResponse::success(['message' => 'Dispositivo desconectado.']);
    }

    public function destroyOthers(Request $request): JsonResponse
    {
        $user = $request->user();
        $current = $user->currentAccessToken();
        $count = $user->tokens()
            ->when($current instanceof PersonalAccessToken, fn ($q) => $q->where('id', '!=', $current->id))
            ->delete();
        AuditService::record('auth.devices_revoked', $user, [], [], ['count' => $count], $user);
        if ($count > 0) {
            SecurityAlert::notify($user, 'auth.devices_revoked', 'Dispositivos desconectados', "{$count} dispositivo(s) foram desconectados.", $request);
        }

        return ApiResponse::success(['revoked' => $count]);
    }
}
