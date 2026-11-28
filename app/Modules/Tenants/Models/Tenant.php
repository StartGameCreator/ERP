<?php

namespace App\Modules\Tenants\Models;

use App\Models\User;
use App\Modules\Audit\Concerns\Auditable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Tenant extends Model
{
    use Auditable, HasUuids, SoftDeletes;

    protected $fillable = ['reseller_id', 'legal_name', 'trade_name', 'tax_id', 'status', 'timezone'];

    public function reseller(): BelongsTo { return $this->belongsTo(Reseller::class); }
    public function branches(): HasMany { return $this->hasMany(Branch::class); }
    public function users(): HasMany { return $this->hasMany(User::class); }
}
