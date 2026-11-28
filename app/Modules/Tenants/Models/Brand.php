<?php

namespace App\Modules\Tenants\Models;

use App\Modules\Audit\Concerns\Auditable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Brand extends Model
{
    use Auditable, HasUuids;

    protected $fillable = ['reseller_id', 'display_name', 'logo_path', 'favicon_path', 'colors', 'support_email'];

    protected function casts(): array
    {
        return ['colors' => 'array'];
    }

    public function reseller(): BelongsTo { return $this->belongsTo(Reseller::class); }
}
