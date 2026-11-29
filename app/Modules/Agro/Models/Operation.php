<?php

namespace App\Modules\Agro\Models;

use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Operação do caderno de campo (com insumos, custo de serviço, carência e colheita). */
class Operation extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'agro_operations';

    protected $guarded = ['id'];

    public const KINDS = ['soil_prep' => 'Preparo do solo', 'planting' => 'Plantio', 'fertilizing' => 'Adubação', 'spraying' => 'Pulverização',
        'irrigation' => 'Irrigação', 'harvest' => 'Colheita', 'other' => 'Outra'];

    protected function casts(): array
    {
        return ['performed_on' => 'date', 'area_ha' => 'decimal:4', 'service_cost_cents' => 'integer', 'safety_interval_days' => 'integer',
            'harvested_quantity' => 'decimal:3', 'canceled_at' => 'datetime'];
    }

    public function inputs(): HasMany
    {
        return $this->hasMany(OperationInput::class, 'operation_id');
    }
}
