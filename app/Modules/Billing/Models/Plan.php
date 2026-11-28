<?php

namespace App\Modules\Billing\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Modules\Billing\Scopes\PlanScope;
use App\Modules\Tenants\Models\Reseller;
use Database\Factories\PlanFactory;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Plano vendido pela plataforma a revendedores (reseller_id NULL) ou por um revendedor às suas empresas. */
#[ScopedBy(PlanScope::class)]
#[UseFactory(PlanFactory::class)]
class Plan extends Model
{
    /** @use HasFactory<PlanFactory> */
    use Auditable, HasFactory, HasUuids;

    protected $fillable = ['reseller_id', 'name', 'description', 'status', 'trial_days', 'limits', 'modules'];

    protected function casts(): array
    {
        return ['limits' => 'array', 'modules' => 'array', 'trial_days' => 'integer'];
    }

    public function reseller(): BelongsTo
    {
        return $this->belongsTo(Reseller::class);
    }

    public function prices(): HasMany
    {
        return $this->hasMany(PlanPrice::class);
    }

    /** Plano da plataforma (vendido a revendedores). */
    public function isPlatformPlan(): bool
    {
        return $this->reseller_id === null;
    }
}
