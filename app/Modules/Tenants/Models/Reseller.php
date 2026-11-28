<?php

namespace App\Modules\Tenants\Models;

use App\Models\User;
use App\Modules\Audit\Concerns\Auditable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Reseller extends Model
{
    use Auditable, HasUuids, SoftDeletes;

    protected $fillable = ['name', 'slug', 'status', 'contact_email'];

    public function tenants(): HasMany { return $this->hasMany(Tenant::class); }
    public function domains(): HasMany { return $this->hasMany(Domain::class); }
    public function brand(): HasOne { return $this->hasOne(Brand::class); }
    public function users(): HasMany { return $this->hasMany(User::class); }
}
