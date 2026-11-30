<?php

namespace App\Modules\Trade\Models;

use App\Modules\MasterData\Models\Product;
use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Item devolvido. */
class ReturnItem extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = ['tenant_id', 'return_id', 'product_id', 'quantity', 'unit_amount_cents', 'total_cents'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'unit_amount_cents' => 'integer', 'total_cents' => 'integer'];
    }

    public $timestamps = false;

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
