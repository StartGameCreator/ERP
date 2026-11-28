<?php

namespace App\Modules\Tenants\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Modules\Tenants\Scopes\ResellerOwnedScope;
use Database\Factories\BrandFactory;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[ScopedBy(ResellerOwnedScope::class)]
#[UseFactory(BrandFactory::class)]
class Brand extends Model
{
    /** @use HasFactory<BrandFactory> */
    use Auditable, HasFactory, HasUuids;

    protected $fillable = ['reseller_id', 'display_name', 'logo_path', 'favicon_path', 'colors', 'support_email', 'default_theme'];

    protected $attributes = ['default_theme' => 'system'];

    protected function casts(): array
    {
        return ['colors' => 'array'];
    }

    public function reseller(): BelongsTo
    {
        return $this->belongsTo(Reseller::class);
    }
}
