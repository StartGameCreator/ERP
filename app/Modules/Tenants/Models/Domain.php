<?php

namespace App\Modules\Tenants\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Modules\Tenants\Scopes\ResellerOwnedScope;
use Database\Factories\DomainFactory;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

#[ScopedBy(ResellerOwnedScope::class)]
#[UseFactory(DomainFactory::class)]
class Domain extends Model
{
    /** @use HasFactory<DomainFactory> */
    use Auditable, HasFactory, HasUuids;

    protected $fillable = ['reseller_id', 'hostname', 'is_primary', 'verified_at'];

    protected $hidden = ['verification_token'];

    protected function casts(): array
    {
        return ['is_primary' => 'boolean', 'verified_at' => 'datetime', 'last_checked_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (Domain $domain) {
            $domain->verification_token ??= Str::lower(Str::random(32));
        });
    }

    public function setHostnameAttribute(string $value): void
    {
        $this->attributes['hostname'] = mb_strtolower(trim($value));
    }

    public function reseller(): BelongsTo
    {
        return $this->belongsTo(Reseller::class);
    }
}
