<?php

namespace App\Modules\Agro\Models;

use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Insumo usado na operação (baixa do estoque da fazenda pelo custo do momento). */
class OperationInput extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'agro_operation_inputs';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'unit_cost_cents' => 'integer'];
    }
}
