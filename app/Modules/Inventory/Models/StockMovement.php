<?php

namespace App\Modules\Inventory\Models;

use App\Modules\MasterData\Models\Product;
use App\Modules\Tenants\Concerns\BelongsToTenant;
use App\Modules\Tenants\Models\Branch;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Movimento de estoque (imutável no banco). O saldo da filial é a soma dos movimentos. */
class StockMovement extends Model
{
    use BelongsToTenant, HasUuids;

    public const UPDATED_AT = null;

    public const REASONS = [
        'purchase_receipt' => 'Recebimento de compra',
        'sale_invoice' => 'Faturamento de venda',
        'sale_return' => 'Devolução de venda',
        'purchase_return' => 'Devolução de compra',
        'adjustment' => 'Ajuste manual',
        'inventory_count' => 'Inventário (contagem)',
        'transfer_in' => 'Transferência recebida',
        'transfer_out' => 'Transferência enviada',
        'field_use' => 'Uso na lavoura (Agro)',
        'harvest' => 'Colheita (Agro)',
        'field_reversal' => 'Estorno de operação de campo (Agro)',
    ];

    protected $fillable = ['tenant_id', 'branch_id', 'product_id', 'direction', 'reason', 'quantity', 'balance_after', 'unit_cost_cents', 'document_type', 'document_id', 'notes', 'user_id'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'balance_after' => 'decimal:3', 'unit_cost_cents' => 'integer', 'created_at' => 'datetime'];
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
