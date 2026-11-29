<?php

namespace App\Modules\Fiscal\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Modules\Tenants\Concerns\BelongsToTenant;
use App\Modules\Tenants\Models\Branch;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** NF-e (55) ou NFC-e (65): chave de acesso, situação na SEFAZ e os XMLs (assinado e autorizado). */
class FiscalDocument extends Model
{
    use Auditable, BelongsToTenant, HasUuids {
        Auditable::auditExcluded as baseAuditExcluded;
    }

    public const STATUSES = [
        'signed' => 'Assinada (aguardando envio)', 'processing' => 'Em processamento', 'authorized' => 'Autorizada',
        'rejected' => 'Rejeitada', 'denied' => 'Denegada', 'canceled' => 'Cancelada', 'contingency' => 'Emitida em contingência',
    ];

    protected $fillable = [
        'tenant_id', 'branch_id', 'model', 'series', 'number', 'access_key', 'environment', 'emission_type', 'status', 'source_type', 'source_id',
        'operation_id', 'recipient_name', 'recipient_document', 'total_cents', 'issued_at', 'xml', 'authorized_xml', 'receipt', 'protocol',
        'status_code', 'status_message', 'authorized_at', 'canceled_at', 'user_id', 'attempts', 'next_attempt_at', 'last_error', 'previous_access_key',
    ];

    protected $hidden = ['xml', 'authorized_xml'];

    /** Segredos e XMLs nunca vão para a trilha de auditoria. @return list<string> */
    protected function auditExcluded(): array
    {
        return [...$this->baseAuditExcluded(), 'xml', 'authorized_xml'];
    }

    protected function casts(): array
    {
        return [
            'model' => 'integer', 'series' => 'integer', 'number' => 'integer', 'environment' => 'integer', 'emission_type' => 'integer',
            'total_cents' => 'integer', 'status_code' => 'integer', 'issued_at' => 'datetime', 'authorized_at' => 'datetime', 'canceled_at' => 'datetime', 'attempts' => 'integer', 'next_attempt_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(FiscalDocumentEvent::class, 'document_id')->orderBy('created_at');
    }
}
