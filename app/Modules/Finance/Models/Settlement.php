<?php

namespace App\Modules\Finance\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Baixa (total ou parcial) de um título, com juros, multa e desconto. */
class Settlement extends Model
{
    use Auditable, BelongsToTenant, HasUuids;

    protected $fillable = ['tenant_id', 'title_id', 'entry_id', 'payment_method_id', 'paid_at', 'principal_cents', 'interest_cents', 'fine_cents', 'discount_cents', 'total_cents', 'reversed_at', 'user_id'];

    protected function casts(): array
    {
        return ['paid_at' => 'date', 'principal_cents' => 'integer', 'interest_cents' => 'integer', 'fine_cents' => 'integer', 'discount_cents' => 'integer', 'total_cents' => 'integer', 'reversed_at' => 'datetime'];
    }

    public function title(): BelongsTo
    {
        return $this->belongsTo(Title::class);
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(FinancialEntry::class, 'entry_id');
    }
}
