<?php

namespace App\Modules\Clinic\Models;

use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Valor pago pela operadora por procedimento (com código TUSS e coparticipação do paciente). */
class InsurerPrice extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'clinic_insurer_prices';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['price_cents' => 'integer', 'copay_cents' => 'integer'];
    }
}
