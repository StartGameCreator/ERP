<?php

namespace App\Modules\Agro\Models;

use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Talhão da fazenda. */
class Field extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'agro_fields';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['area_ha' => 'decimal:4', 'active' => 'boolean'];
    }
}
