<?php

namespace App\Modules\Agenda\Models;

use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Serviço que o profissional faz, com duração e preço próprios opcionais. */
class ProfessionalService extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'agenda_professional_services';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['duration_minutes' => 'integer', 'price_cents' => 'integer'];
    }
}
