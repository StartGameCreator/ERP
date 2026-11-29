<?php

namespace App\Modules\Food\Models;

use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Grupo de opções/adicionais de um produto, com mínimo e máximo de escolhas. */
class ModifierGroup extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'product_modifier_groups';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['min_choices' => 'integer', 'max_choices' => 'integer', 'position' => 'integer'];
    }

    public function modifiers(): HasMany
    {
        return $this->hasMany(Modifier::class, 'group_id')->orderBy('position')->orderBy('name');
    }
}
