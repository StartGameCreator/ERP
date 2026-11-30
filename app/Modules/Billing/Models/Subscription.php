<?php

namespace App\Modules\Billing\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Modules\Billing\Enums\BillingCycle;
use App\Modules\Billing\Scopes\BillingScope;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Assinatura de uma empresa (tenant_id) ou de um revendedor (tenant_id NULL). */
#[ScopedBy(BillingScope::class)]
class Subscription extends Model
{
    use Auditable, HasUuids;

    public const OPEN_STATUSES = ['trialing', 'active', 'past_due', 'suspended'];

    protected $fillable = ['reseller_id', 'tenant_id', 'plan_id', 'cycle', 'amount_cents', 'status', 'trial_ends_at', 'current_period_start', 'current_period_end', 'canceled_at'];

    protected function casts(): array
    {
        return [
            'cycle' => BillingCycle::class,
            'amount_cents' => 'integer',
            'trial_ends_at' => 'datetime',
            'current_period_start' => 'datetime',
            'current_period_end' => 'datetime',
            'canceled_at' => 'datetime',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class)->withoutGlobalScopes();
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class)->withoutGlobalScopes();
    }

    public function reseller(): BelongsTo
    {
        return $this->belongsTo(Reseller::class)->withoutGlobalScopes();
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /** Cliente é um revendedor (vendedor: plataforma). */
    public function isResellerSubscription(): bool
    {
        return $this->tenant_id === null;
    }
}
