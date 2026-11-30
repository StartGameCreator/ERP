<?php

namespace App\Modules\Agro\Models;

use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Plantio de um talhão na safra. */
class Planting extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'agro_plantings';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['area_ha' => 'decimal:4', 'planted_on' => 'date'];
    }

    public function field(): BelongsTo
    {
        return $this->belongsTo(Field::class, 'field_id');
    }
}
