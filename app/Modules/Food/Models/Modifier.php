<?php

namespace App\Modules\Food\Models;

use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Opção de um grupo (ex.: "Bacon", + R$ 4,00). */
class Modifier extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'product_modifiers';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['price_cents' => 'integer', 'active' => 'boolean', 'position' => 'integer'];
    }
}
