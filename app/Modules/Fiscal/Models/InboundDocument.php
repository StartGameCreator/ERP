<?php

namespace App\Modules\Fiscal\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Modules\MasterData\Models\Person;
use App\Modules\Tenants\Concerns\BelongsToTenant;
use App\Modules\Tenants\Models\Branch;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Nota de entrada (XML da NF-e do fornecedor): pendente → recebida (ou descartada). */
class InboundDocument extends Model
{
    use Auditable, BelongsToTenant, HasUuids {
        Auditable::auditExcluded as baseAuditExcluded;
    }

    public const STATUSES = ['pending' => 'Aguardando conferência', 'received' => 'Recebida', 'discarded' => 'Descartada'];

    protected $fillable = [
        'tenant_id', 'branch_id', 'access_key', 'model', 'series', 'number', 'issued_at', 'operation_name', 'supplier_id', 'supplier_document',
        'supplier_name', 'supplier_uf', 'supplier_crt', 'products_cents', 'total_cents', 'totals', 'installments', 'protocol', 'authorized',
        'status', 'purchase_order_id', 'divergences', 'xml', 'user_id', 'received_at',
    ];

    protected $hidden = ['xml'];

    protected function auditExcluded(): array
    {
        return [...$this->baseAuditExcluded(), 'xml'];
    }

    protected function casts(): array
    {
        return [
            'model' => 'integer', 'series' => 'integer', 'number' => 'integer', 'issued_at' => 'datetime', 'supplier_crt' => 'integer',
            'products_cents' => 'integer', 'total_cents' => 'integer', 'totals' => 'array', 'installments' => 'array', 'authorized' => 'boolean',
            'divergences' => 'array', 'received_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(InboundDocumentItem::class)->orderBy('position');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'supplier_id')->withTrashed();
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
