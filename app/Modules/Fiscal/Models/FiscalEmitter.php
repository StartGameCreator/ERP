<?php

namespace App\Modules\Fiscal\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Modules\Tenants\Concerns\BelongsToTenant;
use App\Modules\Tenants\Models\Branch;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Configuração de emissão de uma filial (estabelecimento). Certificado A1, senha e CSC ficam criptografados
 * (cast "encrypted", com a APP_KEY) e ocultos na serialização.
 */
class FiscalEmitter extends Model
{
    use Auditable, BelongsToTenant, HasUuids {
        Auditable::auditExcluded as baseAuditExcluded;
    }

    protected $fillable = [
        'tenant_id', 'branch_id', 'environment', 'nfe_series', 'nfe_next_number', 'nfce_series', 'nfce_next_number', 'csc_id', 'csc_token',
        'certificate_pfx', 'certificate_password', 'certificate_subject', 'certificate_cnpj', 'certificate_valid_from', 'certificate_valid_until',
        'contingency_type', 'contingency_reason', 'contingency_started_at', 'efd_profile', 'efd_activity', 'nfce_offline_since', 'nfce_offline_reason', 'nfse_series', 'nfse_next_number',
    ];

    protected $hidden = ['csc_token', 'certificate_pfx', 'certificate_password'];

    /** Segredos e XMLs nunca vão para a trilha de auditoria. @return list<string> */
    protected function auditExcluded(): array
    {
        return [...$this->baseAuditExcluded(), 'csc_token', 'certificate_pfx', 'certificate_password'];
    }

    protected function casts(): array
    {
        return [
            'environment' => 'integer', 'nfe_series' => 'integer', 'nfe_next_number' => 'integer', 'nfce_series' => 'integer', 'nfce_next_number' => 'integer',
            'csc_token' => 'encrypted', 'certificate_pfx' => 'encrypted', 'certificate_password' => 'encrypted',
            'certificate_valid_from' => 'datetime', 'certificate_valid_until' => 'datetime', 'contingency_type' => 'integer', 'contingency_started_at' => 'datetime', 'efd_activity' => 'integer', 'nfce_offline_since' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function hasCertificate(): bool
    {
        return $this->getRawOriginal('certificate_pfx') !== null;
    }
}
