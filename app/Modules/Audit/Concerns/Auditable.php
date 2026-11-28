<?php

namespace App\Modules\Audit\Concerns;

use App\Modules\Audit\Services\AuditService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** Registra created/updated/deleted na trilha de auditoria (sem campos sensíveis). */
trait Auditable
{
    public static function bootAuditable(): void
    {
        static::created(function (Model $m) {
            AuditService::record(self::auditEvent($m, 'created'), $m, [], $m->auditFilter($m->getAttributes()));
        });

        static::updated(function (Model $m) {
            $changes = $m->auditFilter($m->getChanges());
            if ($changes === []) {
                return;
            }
            $old = array_intersect_key($m->getOriginal(), $changes);
            AuditService::record(self::auditEvent($m, 'updated'), $m, $old, $changes);
        });

        static::deleted(function (Model $m) {
            AuditService::record(self::auditEvent($m, 'deleted'), $m, $m->auditFilter($m->getOriginal()));
        });
    }

    protected function auditExcluded(): array
    {
        return [
            'password', 'remember_token', 'mfa_secret', 'mfa_recovery_codes',
            'mfa_last_used_step', 'last_login_at', 'last_login_ip', 'updated_at', 'created_at',
        ];
    }

    protected function auditFilter(array $attributes): array
    {
        return array_diff_key($attributes, array_flip($this->auditExcluded()));
    }

    private static function auditEvent(Model $m, string $action): string
    {
        return Str::snake(class_basename($m)).'.'.$action;
    }
}
