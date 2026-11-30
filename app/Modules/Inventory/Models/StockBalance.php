<?php

namespace App\Modules\Inventory\Models;

use App\Modules\MasterData\Models\Product;
use App\Modules\Tenants\Concerns\BelongsToTenant;
use App\Modules\Tenants\Models\Branch;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Saldo de um produto numa filial: físico (quantity) e reservado por pedidos confirmados. */
class StockBalance extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = ['tenant_id', 'branch_id', 'product_id', 'quantity', 'reserved'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'reserved' => 'decimal:3'];
    }

    public function available(): string
    {
        return bcsub((string) $this->quantity, (string) $this->reserved, 3);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
