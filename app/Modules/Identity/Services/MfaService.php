<?php

namespace App\Modules\Identity\Services;

use App\Models\User;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/** MFA por TOTP (RFC 6238) com códigos de recuperação e proteção contra reuso. */
class MfaService
{
    public function __construct(private Google2FA $g2fa) {}

    public function newSecret(): string
    {
        return $this->g2fa->generateSecretKey(32);
    }

    public function otpAuthUrl(User $user, string $secret): string
    {
        return $this->g2fa->getQRCodeUrl(config('erp.mfa_issuer'), $user->email, $secret);
    }

    public function verifyCode(User $user, string $code): bool
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';

        if (preg_match('/^\d{6}$/', $code) && $user->mfa_secret) {
            $step = $this->g2fa->verifyKeyNewer($user->mfa_secret, $code, (int) ($user->mfa_last_used_step ?? 0));
            if ($step === false) {
                return false;
            }
            if (is_int($step)) {
                $user->forceFill(['mfa_last_used_step' => $step])->saveQuietly();
            }

            return true;
        }

        return $this->consumeRecoveryCode($user, $code);
    }

    /** @return array<int,string> códigos em texto puro (exibidos uma única vez) */
    public function issueRecoveryCodes(User $user): array
    {
        $plain = collect(range(1, 8))
            ->map(fn () => Str::lower(Str::random(5).'-'.Str::random(5)))
            ->all();

        $user->forceFill(['mfa_recovery_codes' => array_map(fn ($c) => hash('sha256', $c), $plain)])->saveQuietly();

        return $plain;
    }

    private function consumeRecoveryCode(User $user, string $code): bool
    {
        $hash = hash('sha256', Str::lower($code));
        $codes = $user->mfa_recovery_codes ?? [];

        foreach ($codes as $i => $stored) {
            if (hash_equals($stored, $hash)) {
                unset($codes[$i]);
                $user->forceFill(['mfa_recovery_codes' => array_values($codes)])->saveQuietly();

                return true;
            }
        }

        return false;
    }
}
