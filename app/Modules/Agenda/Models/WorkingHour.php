<?php

namespace App\Modules\Agenda\Models;

use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Intervalo do expediente semanal (0 = domingo), no fuso da empresa. */
class WorkingHour extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'agenda_working_hours';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['weekday' => 'integer'];
    }
}
