<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Audit\Services\AuditService;
use App\Modules\Identity\Exceptions\AuthFailure;
use App\Modules\Identity\Notifications\SecurityAlert;
use App\Modules\Identity\Services\LoginService;
use App\Modules\Identity\Services\SessionRegistry;
use App\Modules\Identity\Support\UserPresenter;
use App\Modules\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController
{
    public function __construct(private LoginService $login, private SessionRegistry $sessions) {}

    /** Login de SPA (sessão por cookie). Exige requisição de origem autorizada (Sanctum stateful). */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
            'mfa_code' => ['nullable', 'string', 'max:20'],
            'remember' => ['nullable', 'boolean'],
        ]);

        if (! $request->hasSession()) {
            throw new AuthFailure(
                'STATEFUL_REQUIRED',
                'Login por sessão exige requisição de origem autorizada (SPA). Aplicativos devem usar /auth/token.',
                400
            );
        }

        $user = $this->login->authenticate($data['email'], $data['password'], $data['mfa_code'] ?? null, (string) $request->ip());

        Auth::guard('web')->login($user, (bool) ($data['remember'] ?? false));
        $request->session()->regenerate();
        $this->sessions->register($user, $request);
        $user->forceFill(['last_login_at' => now(), 'last_login_ip' => $request->ip()])->saveQuietly();
        AuditService::record('auth.login', $user, [], [], ['method' => 'session'], $user);

        return ApiResponse::success(['user' => UserPresenter::toArray($user)]);
    }

    /** Login de aplicativos (token pessoal Sanctum, vinculado a um dispositivo). */
    public function token(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
            'device_name' => ['required', 'string', 'max:100'],
            'mfa_code' => ['nullable', 'string', 'max:20'],
        ]);

        $user = $this->login->authenticate($data['email'], $data['password'], $data['mfa_code'] ?? null, (string) $request->ip());

        $expires = now()->addDays(30);
        $token = $user->createToken($data['device_name'], ['*'], $expires);
        $user->forceFill(['last_login_at' => now(), 'last_login_ip' => $request->ip()])->saveQuietly();
        AuditService::record('auth.token_issued', $user, [], [], ['device' => $data['device_name']], $user);
        SecurityAlert::notify($user, 'auth.token_issued', 'Novo dispositivo conectado', "O dispositivo \"{$data['device_name']}\" acessou sua conta.", $request);

        return ApiResponse::success([
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $expires->toIso8601String(),
            'user' => UserPresenter::toArray($user),
        ], 201);
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        $current = $user->currentAccessToken();

        if ($current instanceof PersonalAccessToken) {
            $current->delete();
        } else {
            Auth::guard('web')->logout();
            if ($request->hasSession()) {
                $this->sessions->forget($user, $request->session()->getId());
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }
        }
        AuditService::record('auth.logout', $user, [], [], [], $user);

        return ApiResponse::success(['message' => 'Sessão encerrada.']);
    }
}
