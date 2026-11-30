<?php

namespace App\Modules\Tenants\Models;

use App\Models\User;
use App\Modules\Audit\Concerns\Auditable;
use App\Modules\Tenants\Scopes\TenantScope;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[ScopedBy(TenantScope::class)]
#[UseFactory(TenantFactory::class)]
class Tenant extends Model
{
    /** @use HasFactory<TenantFactory> */
    use Auditable, HasFactory, HasUuids, SoftDeletes;

    protected $fillable = ['reseller_id', 'legal_name', 'trade_name', 'tax_id', 'status', 'timezone', 'max_users', 'max_branches'];

    protected function casts(): array
    {
        return ['max_users' => 'integer', 'max_branches' => 'integer', 'modules' => 'array', 'fiscal_presumption' => 'array', 'fiscal_sped' => 'array', 'agenda_booking' => 'array'];
    }

    /**
     * Motivo da suspensão: "manual" por padrão; a cobrança grava "billing" e só reativa o que ela suspendeu.
     */
    protected static function booted(): void
    {
        static::saving(function (self $model) {
            if (! $model->isDirty('status')) {
                return;
            }
            if ($model->status === 'active') {
                $model->suspended_reason = null;
            } elseif (! $model->isDirty('suspended_reason')) {
                $model->suspended_reason = 'manual';
            }
        });
    }

    public function reseller(): BelongsTo
    {
        return $this->belongsTo(Reseller::class);
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
