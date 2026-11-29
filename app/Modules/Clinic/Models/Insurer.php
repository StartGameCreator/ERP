<?php

namespace App\Modules\Clinic\Models;

use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Operadora de convênio (recebe os títulos dos lotes pela pessoa do cadastro). */
class Insurer extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'clinic_insurers';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['payment_days' => 'integer', 'active' => 'boolean'];
    }

    public function plans(): HasMany
    {
        return $this->hasMany(InsurancePlan::class, 'insurer_id')->orderBy('name');
    }

    public function prices(): HasMany
    {
        return $this->hasMany(InsurerPrice::class, 'insurer_id');
    }
}
