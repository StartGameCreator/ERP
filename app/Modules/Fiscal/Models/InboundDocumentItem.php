<?php

namespace App\Modules\Fiscal\Models;

use App\Modules\MasterData\Models\Product;
use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Item da nota de entrada: como veio do fornecedor + vínculo com o nosso produto, créditos e custo. */
class InboundDocumentItem extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = [
        'tenant_id', 'inbound_document_id', 'position', 'supplier_code', 'description', 'gtin', 'ncm', 'cest', 'cfop', 'unit', 'quantity',
        'gross_cents', 'discount_cents', 'freight_cents', 'insurance_cents', 'other_cents', 'taxes', 'product_id', 'conversion_factor', 'credits', 'cost_cents',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer', 'quantity' => 'decimal:4', 'gross_cents' => 'integer', 'discount_cents' => 'integer', 'freight_cents' => 'integer',
            'insurance_cents' => 'integer', 'other_cents' => 'integer', 'taxes' => 'array', 'conversion_factor' => 'decimal:6', 'credits' => 'array', 'cost_cents' => 'integer',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
