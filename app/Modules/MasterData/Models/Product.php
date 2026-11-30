<?php

namespace App\Modules\MasterData\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Modules\Tenants\Concerns\BelongsToTenant;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Produto ou serviço com dados fiscais básicos (NCM, CEST, origem); sem cálculo de impostos (Fase 9). */
#[UseFactory(ProductFactory::class)]
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use Auditable, BelongsToTenant, HasFactory, HasUuids, SoftDeletes;

    protected $fillable = [
        'tenant_id', 'type', 'code', 'name', 'description', 'unit_id', 'category_id', 'barcode', 'ncm', 'cest', 'origin', 'ex_tipi', 'sped_item_type', 'class_trib', 'cost_cents', 'price_cents', 'active',
        'service_code', 'national_tax_code', 'nbs', 'federal_retentions', 'kitchen_station',
    ];

    protected function casts(): array
    {
        return ['origin' => 'integer', 'cost_cents' => 'integer', 'price_cents' => 'integer', 'active' => 'boolean', 'federal_retentions' => 'array'];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
