<?php

namespace App\Modules\Billing\Models;

use App\Modules\Billing\Enums\BillingCycle;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlanPrice extends Model
{
    use HasUuids;

    protected $fillable = ['plan_id', 'cycle', 'amount_cents'];

    protected function casts(): array
    {
        return ['cycle' => BillingCycle::class, 'amount_cents' => 'integer'];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }
}
