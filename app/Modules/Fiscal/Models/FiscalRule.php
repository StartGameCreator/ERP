<?php

namespace App\Modules\Fiscal\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Modules\Fiscal\Concerns\SharedWithPlatform;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Regra fiscal de UM tributo: condições (nulo = qualquer) → resultado, com vigência e fonte legal. */
class FiscalRule extends Model
{
    use Auditable, HasUuids, SharedWithPlatform;

    public const TAXES = [
        'cfop' => 'CFOP',
        'icms' => 'ICMS',
        'icms_st' => 'ICMS-ST',
        'ipi' => 'IPI',
        'pis_cofins' => 'PIS/COFINS',
        'ibs_cbs' => 'CBS/IBS',
        'iss' => 'ISS',
    ];

    public const CONDITIONS = [
        'operation_kind', 'operation_id', 'issuer_regime', 'uf_origin', 'uf_destination', 'scope', 'recipient_type',
        'final_consumer', 'ncm_prefix', 'cest', 'product_origin', 'item_nature', 'product_id', 'municipality', 'service_code',
    ];

    protected $fillable = [
        'tenant_id', 'tax', 'name', ...self::CONDITIONS, 'result', 'valid_from', 'valid_until', 'legal_act', 'validated', 'active', 'notes', 'user_id', 'seed_key',
    ];

    protected function casts(): array
    {
        return [
            'result' => 'array', 'valid_from' => 'date', 'valid_until' => 'date', 'validated' => 'boolean', 'active' => 'boolean',
            'final_consumer' => 'boolean', 'product_origin' => 'integer',
        ];
    }

    public function operation(): BelongsTo
    {
        return $this->belongsTo(FiscalOperation::class, 'operation_id');
    }
}
