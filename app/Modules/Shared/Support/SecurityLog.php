<?php

namespace App\Modules\Shared\Support;

use Illuminate\Support\Facades\Log;
use Throwable;

/** Eventos de segurança em canal próprio (storage/logs/security-AAAA-MM-DD.log). Nunca registrar segredos. */
final class SecurityLog
{
    public static function warning(string $event, array $context = []): void
    {
        self::write('warning', $event, $context);
    }

    public static function info(string $event, array $context = []): void
    {
        self::write('info', $event, $context);
    }

    private static function write(string $level, string $event, array $context): void
    {
        try {
            $request = app()->bound('request') ? request() : null;
            Log::channel('security')->{$level}($event, $context + [
                'ip' => $request?->ip(),
                'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 200) : null,
                'request_id' => $request?->attributes->get('request_id'),
            ]);
        } catch (Throwable) {
            // Falha de log nunca pode derrubar a requisição.
        }
    }
}
