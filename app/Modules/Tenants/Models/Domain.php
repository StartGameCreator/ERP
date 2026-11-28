<?php

namespace App\Modules\Tenants\Models;

use App\Modules\Audit\Concerns\Auditable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Domain extends Model
{
    use Auditable, HasUuids;

    protected $fillable = ['reseller_id', 'hostname', 'is_primary', 'verified_at'];

    protected function casts(): array
    {
        return ['is_primary' => 'boolean', 'verified_at' => 'datetime'];
    }

    public function setHostnameAttribute(string $value): void
    {
        $this->attributes['hostname'] = mb_strtolower(trim($value));
    }

    public function reseller(): BelongsTo { return $this->belongsTo(Reseller::class); }
}
