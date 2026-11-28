<?php

namespace App\Modules\Trade\Models;

use App\Modules\MasterData\Models\Product;
use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Item de orçamento/pedido (descrição e preço gravados no momento da venda). */
class SalesOrderItem extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = ['tenant_id', 'sales_order_id', 'product_id', 'description', 'quantity', 'unit_price_cents', 'discount_cents', 'total_cents', 'position'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'unit_price_cents' => 'integer', 'discount_cents' => 'integer', 'total_cents' => 'integer', 'position' => 'integer'];
    }

    public $timestamps = false;

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
