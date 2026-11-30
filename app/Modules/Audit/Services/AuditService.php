<?php

namespace App\Modules\Audit\Services;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Throwable;

class AuditService
{
    public static function record(
        string $event,
        ?Model $auditable = null,
        array $old = [],
        array $new = [],
        array $metadata = [],
        ?Authenticatable $actor = null,
    ): AuditLog {
        $request = app()->bound('request') ? request() : null;
        $actor ??= $request?->user();

        $tenantId = $auditable instanceof Tenant
            ? $auditable->getKey()
            : ($auditable?->getAttribute('tenant_id') ?? $actor?->tenant_id);
        $resellerId = $auditable instanceof Reseller
            ? $auditable->getKey()
            : ($auditable?->getAttribute('reseller_id') ?? $actor?->reseller_id);

        $log = AuditLog::create([
            'occurred_at' => now(),
            'user_id' => $actor?->getAuthIdentifier(),
            'tenant_id' => $tenantId,
            'reseller_id' => $resellerId,
            'event' => $event,
            'auditable_type' => $auditable ? $auditable::class : null,
            'auditable_id' => $auditable?->getKey(),
            'old_values' => $old ?: null,
            'new_values' => $new ?: null,
            'metadata' => $metadata ?: null,
            'ip_address' => $request?->ip(),
            'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 512) : null,
            'request_id' => $request?->attributes->get('request_id'),
        ]);

        self::mirror($log);

        return $log;
    }

    /** Espelha o evento no canal de log "audit" (arquivo), útil para SIEM; a fonte da verdade é a tabela. */
    private static function mirror(AuditLog $log): void
    {
        try {
            Log::channel('audit')->info($log->event, [
                'audit_id' => $log->id,
                'user_id' => $log->user_id,
                'tenant_id' => $log->tenant_id,
                'reseller_id' => $log->reseller_id,
                'auditable' => $log->auditable_type.':'.$log->auditable_id,
                'request_id' => $log->request_id,
            ]);
        } catch (Throwable) {
            // log nunca derruba a operação
        }
    }
}
