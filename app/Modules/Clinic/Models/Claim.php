<?php

namespace App\Modules\Clinic\Models;

use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Guia de um atendimento por convênio (vai para um lote e volta paga, glosada ou parcial). */
class Claim extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'clinic_claims';

    protected $guarded = ['id'];

    public const STATUSES = ['pending' => 'A enviar', 'batched' => 'Enviada', 'paid' => 'Paga', 'partial' => 'Paga em parte', 'denied' => 'Glosada'];

    protected function casts(): array
    {
        return ['service_date' => 'date', 'amount_cents' => 'integer', 'paid_cents' => 'integer'];
    }
}
