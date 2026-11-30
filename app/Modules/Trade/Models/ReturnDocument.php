<?php

namespace App\Modules\Trade\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Devolução de venda (kind sale: volta ao estoque) ou de compra (kind purchase: sai do estoque). */
class ReturnDocument extends Model
{
    use Auditable, BelongsToTenant, HasUuids;

    protected $fillable = ['tenant_id', 'branch_id', 'kind', 'number', 'sales_order_id', 'purchase_order_id', 'total_cents', 'reason', 'user_id'];

    protected function casts(): array
    {
        return ['number' => 'integer', 'total_cents' => 'integer'];
    }

    protected $table = 'returns';

    public function items(): HasMany
    {
        return $this->hasMany(ReturnItem::class, 'return_id');
    }
}
