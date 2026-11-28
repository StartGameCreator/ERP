<?php

namespace App\Modules\Fiscal\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Modules\Fiscal\Concerns\SharedWithPlatform;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Natureza da operação (venda, devolução, transferência, remessa…) com o mapa de CFOP por natureza do item. */
class FiscalOperation extends Model
{
    use Auditable, HasUuids, SharedWithPlatform;

    public const KINDS = [
        'sale' => 'Venda',
        'sale_return' => 'Devolução de venda',
        'purchase_return' => 'Devolução de compra',
        'transfer' => 'Transferência entre filiais',
        'bonus' => 'Bonificação, doação ou brinde',
        'repair_shipment' => 'Remessa para conserto ou reparo',
        'demo_shipment' => 'Remessa para demonstração',
        'industrialization_shipment' => 'Remessa para industrialização por encomenda',
    ];

    /** Chaves do mapa de CFOP: natureza do item e situação de ST. */
    public const CFOP_KEYS = ['resale', 'production', 'st_substitute_resale', 'st_substitute_production', 'st_substituted', 'non_contributor_resale', 'non_contributor_production'];

    protected $fillable = ['tenant_id', 'kind', 'name', 'direction', 'purpose', 'is_revenue', 'cfops', 'active', 'notes'];

    protected function casts(): array
    {
        return ['purpose' => 'integer', 'is_revenue' => 'boolean', 'cfops' => 'array', 'active' => 'boolean'];
    }
}
