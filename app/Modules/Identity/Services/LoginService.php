<?php

namespace App\Modules\Identity\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Identity\Exceptions\AuthFailure;
use App\Modules\Shared\Support\SecurityLog;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/** Validação de credenciais + MFA + limite de tentativas (usado por sessão SPA e por token). */
class LoginService
{
    private const MAX_ATTEMPTS = 5;
    private const DECAY_SECONDS = 60;

    public function __construct(private MfaService $mfa) {}

    public function authenticate(string $email, string $password, ?string $mfaCode, string $ip): User
    {
        $email = mb_strtolower(trim($email));
        $key = 'login:'.$email.'|'.$ip;

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            $wait = RateLimiter::availableIn($key);
            AuditService::record('auth.login_throttled', null, [], [], ['email' => $email]);
            SecurityLog::warning('auth.login_throttled', ['email' => $email, 'retry_after' => $wait]);
            throw new AuthFailure(
                'TOO_MANY_ATTEMPTS',
                "Muitas tentativas. Tente novamente em {$wait} segundos.",
                429,
                ['retry_after' => $wait],
                ['Retry-After' => (string) $wait],
            );
        }

        $user = User::query()->where('email', $email)->first();

        if (! $user || ! Hash::check($password, $user->password) || $user->status !== 'active') {
            RateLimiter::hit($key, self::DECAY_SECONDS);
            AuditService::record('auth.login_failed', null, [], [], ['email' => $email], $user);
            SecurityLog::warning('auth.login_failed', ['email' => $email, 'user_exists' => $user !== null]);
            throw new AuthFailure('INVALID_CREDENTIALS', 'E-mail ou senha inválidos.', 401);
        }

        if ($user->hasMfa()) {
            if ($mfaCode === null || trim($mfaCode) === '') {
                throw new AuthFailure('MFA_REQUIRED', 'Informe o código de autenticação em duas etapas.', 401, ['mfa_required' => true]);
            }
            if (! $this->mfa->verifyCode($user, $mfaCode)) {
                RateLimiter::hit($key, self::DECAY_SECONDS);
                AuditService::record('auth.mfa_failed', null, [], [], [], $user);
                SecurityLog::warning('auth.mfa_failed', ['user_id' => $user->id]);
                throw new AuthFailure('INVALID_MFA_CODE', 'Código de autenticação inválido.', 401);
            }
        }

        RateLimiter::clear($key);

        return $user;
    }
}
