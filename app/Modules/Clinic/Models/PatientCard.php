<?php

namespace App\Modules\Clinic\Models;

use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Carteirinha do paciente num plano. */
class PatientCard extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'clinic_patient_cards';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['valid_until' => 'date', 'active' => 'boolean'];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(InsurancePlan::class, 'plan_id');
    }
}
