<?php

namespace App\Modules\Agenda\Models;

use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Profissional que atende na agenda (por filial; pode estar ligado a um usuário). */
class Professional extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'agenda_professionals';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'online' => 'boolean', 'position' => 'integer'];
    }

    public function hours(): HasMany
    {
        return $this->hasMany(WorkingHour::class, 'professional_id')->orderBy('weekday')->orderBy('starts');
    }

    public function services(): HasMany
    {
        return $this->hasMany(ProfessionalService::class, 'professional_id');
    }
}
