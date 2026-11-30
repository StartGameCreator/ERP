<?php

namespace App\Modules\MasterData\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Unidade de medida (UN, KG, CX…). */
class Unit extends Model
{
    use Auditable, BelongsToTenant, HasUuids;

    protected $fillable = ['tenant_id', 'code', 'name', 'decimals', 'active'];

    protected function casts(): array
    {
        return ['decimals' => 'integer', 'active' => 'boolean'];
    }
}
