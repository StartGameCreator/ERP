<?php

namespace App\Modules\Tenants\Models;

use App\Modules\Audit\Concerns\Auditable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Branch extends Model
{
    use Auditable, HasUuids, SoftDeletes;

    protected $fillable = ['tenant_id', 'name', 'code', 'is_headquarters', 'address', 'status'];

    protected function casts(): array
    {
        return ['is_headquarters' => 'boolean', 'address' => 'array'];
    }

    public function tenant(): BelongsTo { return $this->belongsTo(Tenant::class); }
}
