<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Audit\Services\AuditService;
use App\Modules\Identity\Notifications\SecurityAlert;
use App\Modules\Identity\Services\SessionRegistry;
use App\Modules\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Sessões de navegador (cookie) do usuário autenticado. */
class SessionController
{
    public function __construct(private SessionRegistry $sessions) {}

    public function index(Request $request): JsonResponse
    {
        return ApiResponse::success($this->sessions->list($request->user(), $this->currentSid($request)));
    }

    public function destroy(Request $request, string $ref): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->sessions->revoke($user, $ref, $this->currentSid($request)), 404);
        AuditService::record('auth.session_revoked', $user, [], [], [], $user);
        SecurityAlert::notify($user, 'auth.session_revoked', 'Sessão encerrada', 'Uma sessão do navegador foi encerrada na sua conta.', $request);

        return ApiResponse::success(['message' => 'Sessão encerrada.']);
    }

    public function destroyOthers(Request $request): JsonResponse
    {
        $user = $request->user();
        $count = $this->sessions->revokeOthers($user, $this->currentSid($request));
        AuditService::record('auth.sessions_revoked', $user, [], [], ['count' => $count], $user);
        if ($count > 0) {
            SecurityAlert::notify($user, 'auth.sessions_revoked', 'Sessões encerradas', "{$count} sessão(ões) do navegador foram encerradas.", $request);
        }

        return ApiResponse::success(['revoked' => $count]);
    }

    private function currentSid(Request $request): ?string
    {
        return $request->hasSession() ? $request->session()->getId() : null;
    }
}
