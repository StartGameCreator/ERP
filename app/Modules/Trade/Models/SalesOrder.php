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

/** Orçamento (type quote) ou pedido de venda (type order). */
class SalesOrder extends Model
{
    use Auditable, BelongsToTenant, HasUuids;

    protected $fillable = ['tenant_id', 'branch_id', 'type', 'number', 'status', 'customer_id', 'price_table_id', 'payment_method_id', 'payment_term_id', 'quote_id', 'issue_date', 'valid_until', 'subtotal_cents', 'discount_cents', 'total_cents', 'notes', 'user_id', 'confirmed_at', 'invoiced_at', 'canceled_at', 'fiscal_operation_id', 'channel'];

    protected function casts(): array
    {
        return ['number' => 'integer', 'issue_date' => 'date', 'valid_until' => 'date', 'subtotal_cents' => 'integer', 'discount_cents' => 'integer', 'total_cents' => 'integer', 'confirmed_at' => 'datetime', 'invoiced_at' => 'datetime', 'canceled_at' => 'datetime', 'fiscal_messages' => 'array', 'tax_totals' => 'array', 'taxes_added_cents' => 'integer', 'withheld_cents' => 'integer', 'service_fee_cents' => 'integer', 'delivery_fee_cents' => 'integer', 'taxes_frozen_at' => 'datetime'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(SalesOrderItem::class)->orderBy('position');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'customer_id')->withTrashed();
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function isQuote(): bool
    {
        return $this->type === 'quote';
    }
}
