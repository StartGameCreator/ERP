<?php

namespace App\Modules\Food\Models;

use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Mesa da filial (número único na filial). */
class FoodTable extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'food_tables';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['number' => 'integer', 'seats' => 'integer', 'active' => 'boolean'];
    }
}
