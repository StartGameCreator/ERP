<?php

namespace App\Modules\Marketplace\Models;

use App\Models\User;
use App\Modules\Tenants\Concerns\BelongsToTenant;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Vínculo entre uma loja do marketplace (store_ref) e uma empresa do ERP. */
class MarketplaceLink extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = ['tenant_id', 'store_ref', 'integration_user_id', 'webhook_url', 'active', 'last_notified_at', 'last_error'];

    protected $hidden = ['webhook_url'];

    protected function casts(): array
    {
        return ['webhook_url' => 'encrypted', 'active' => 'boolean', 'last_notified_at' => 'datetime'];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function integrationUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'integration_user_id');
    }
}
