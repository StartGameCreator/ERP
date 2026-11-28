<?php

namespace App\Modules\Trade\Models;

use App\Modules\MasterData\Models\Product;
use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Item de pedido de compra. */
class PurchaseOrderItem extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = ['tenant_id', 'purchase_order_id', 'product_id', 'description', 'quantity', 'unit_cost_cents', 'total_cents', 'position'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'unit_cost_cents' => 'integer', 'total_cents' => 'integer', 'position' => 'integer'];
    }

    public $timestamps = false;

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
