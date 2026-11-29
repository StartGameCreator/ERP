<?php

namespace App\Modules\Agro\Models;

use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Fazenda (propriedade rural), ligada à filial onde ficam os insumos e a produção. */
class Farm extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'agro_farms';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['area_ha' => 'decimal:4', 'active' => 'boolean'];
    }

    public function fields(): HasMany
    {
        return $this->hasMany(Field::class, 'farm_id')->orderBy('name');
    }
}
