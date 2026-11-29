<?php

namespace App\Modules\Clinic\Models;

use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Lote de guias enviado à operadora; gera o título a receber. */
class ClaimBatch extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'clinic_claim_batches';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['number' => 'integer', 'total_cents' => 'integer', 'paid_cents' => 'integer', 'denied_cents' => 'integer', 'sent_at' => 'datetime', 'settled_at' => 'datetime'];
    }
}
