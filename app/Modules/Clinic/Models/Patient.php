<?php

namespace App\Modules\Clinic\Models;

use App\Modules\MasterData\Models\Person;
use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Ficha clínica do paciente (pessoa do cadastro). Dados de saúde criptografados com a APP_KEY. */
class Patient extends Model
{
    use BelongsToTenant, HasUuids;

    /** Campos sensíveis: só para quem tem a permissão do prontuário. */
    public const HEALTH = ['blood_type', 'allergies', 'conditions', 'medications', 'emergency_contact', 'notes'];

    protected $table = 'clinic_patients';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['birth_date' => 'date', 'allergies' => 'encrypted', 'conditions' => 'encrypted', 'medications' => 'encrypted',
            'emergency_contact' => 'encrypted:array', 'notes' => 'encrypted'];
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'person_id');
    }
}
