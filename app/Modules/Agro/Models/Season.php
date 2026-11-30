<?php

namespace App\Modules\Agro\Models;

use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Safra de uma cultura na fazenda, com o produto colhido e a meta de produtividade. */
class Season extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'agro_seasons';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'target_yield' => 'decimal:2'];
    }

    public function plantings(): HasMany
    {
        return $this->hasMany(Planting::class, 'season_id');
    }
}
