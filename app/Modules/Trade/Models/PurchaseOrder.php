<?php

namespace App\Modules\Trade\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Modules\MasterData\Models\Person;
use App\Modules\Tenants\Concerns\BelongsToTenant;
use App\Modules\Tenants\Models\Branch;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Pedido de compra: rascunho → enviado → recebido (entrada no estoque) ou cancelado. */
class PurchaseOrder extends Model
{
    use Auditable, BelongsToTenant, HasUuids;

    protected $fillable = ['tenant_id', 'branch_id', 'number', 'status', 'supplier_id', 'payment_term_id', 'issue_date', 'expected_date', 'total_cents', 'notes', 'user_id', 'received_at', 'canceled_at', 'source', 'invoice_key', 'payable_cents'];

    protected function casts(): array
    {
        return ['number' => 'integer', 'issue_date' => 'date', 'expected_date' => 'date', 'total_cents' => 'integer', 'received_at' => 'datetime', 'canceled_at' => 'datetime'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class)->orderBy('position');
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
