<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Audit\Services\AuditService;
use App\Modules\Identity\Exceptions\AuthFailure;
use App\Modules\Identity\Notifications\SecurityAlert;
use App\Modules\Identity\Services\MfaService;
use App\Modules\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class MfaController
{
    public function __construct(private MfaService $mfa) {}

    /** Gera um segredo pendente. O MFA só vale depois de confirmado com um código. */
    public function setup(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->hasMfa()) {
            throw new AuthFailure('MFA_ALREADY_ENABLED', 'O MFA já está ativo.', 409);
        }

        $secret = $this->mfa->newSecret();
        $user->forceFill(['mfa_secret' => $secret, 'mfa_enabled_at' => null, 'mfa_last_used_step' => null])->saveQuietly();

        return ApiResponse::success([
            'secret' => $secret,
            'otpauth_url' => $this->mfa->otpAuthUrl($user, $secret),
        ]);
    }

    public function confirm(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);
        $user = $request->user();

        if ($user->hasMfa() || ! $user->mfa_secret) {
            throw new AuthFailure('MFA_NOT_PENDING', 'Não há configuração de MFA pendente.', 409);
        }
        if (! $this->mfa->verifyCode($user, $data['code'])) {
            throw new AuthFailure('INVALID_MFA_CODE', 'Código de autenticação inválido.', 422);
        }

        $user->forceFill(['mfa_enabled_at' => now()])->saveQuietly();
        $codes = $this->mfa->issueRecoveryCodes($user);
        AuditService::record('auth.mfa_enabled', $user, [], [], [], $user);
        SecurityAlert::notify($user, 'auth.mfa_enabled', 'Autenticação em duas etapas ativada', 'Sua conta agora exige um código do autenticador no login.', $request);

        return ApiResponse::success(['recovery_codes' => $codes]);
    }

    public function disable(Request $request): JsonResponse
    {
        $data = $request->validate([
            'password' => ['required', 'string'],
            'code' => ['required', 'string', 'max:20'],
        ]);
        $user = $request->user();

        if (! $user->hasMfa()) {
            throw new AuthFailure('MFA_NOT_ENABLED', 'O MFA não está ativo.', 409);
        }
        if (! Hash::check($data['password'], $user->password)) {
            throw new AuthFailure('INVALID_CURRENT_PASSWORD', 'Senha incorreta.', 422);
        }
        if (! $this->mfa->verifyCode($user, $data['code'])) {
            throw new AuthFailure('INVALID_MFA_CODE', 'Código de autenticação inválido.', 422);
        }

        $user->forceFill([
            'mfa_secret' => null, 'mfa_recovery_codes' => null,
            'mfa_enabled_at' => null, 'mfa_last_used_step' => null,
        ])->saveQuietly();
        AuditService::record('auth.mfa_disabled', $user, [], [], [], $user);
        SecurityAlert::notify($user, 'auth.mfa_disabled', 'Autenticação em duas etapas desativada', 'A proteção em duas etapas foi removida da sua conta. Se não foi você, troque a senha.', $request);

        return ApiResponse::success(['message' => 'MFA desativado.']);
    }
}
