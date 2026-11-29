<?php

namespace App\Modules\Tenants\Models;

use App\Models\User;
use App\Modules\Audit\Concerns\Auditable;
use App\Modules\Tenants\Scopes\ResellerScope;
use Database\Factories\ResellerFactory;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

#[ScopedBy(ResellerScope::class)]
#[UseFactory(ResellerFactory::class)]
class Reseller extends Model
{
    /** @use HasFactory<ResellerFactory> */
    use Auditable, HasFactory, HasUuids, SoftDeletes;

    protected $fillable = ['name', 'slug', 'status', 'contact_email', 'max_tenants', 'uf', 'city_ibge'];

    protected function casts(): array
    {
        return ['max_tenants' => 'integer', 'modules' => 'array'];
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

    public function tenants(): HasMany
    {
        return $this->hasMany(Tenant::class);
    }

    public function domains(): HasMany
    {
        return $this->hasMany(Domain::class);
    }

    public function brand(): HasOne
    {
        return $this->hasOne(Brand::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
