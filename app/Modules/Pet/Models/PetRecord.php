<?php

namespace App\Modules\Pet\Models;

use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Registro do prontuário veterinário (só inclusão). Vacina/vermífugo com lote e próxima dose. */
class PetRecord extends Model
{
    use BelongsToTenant, HasUuids;

    public const KINDS = ['consultation' => 'Consulta', 'vaccine' => 'Vacina', 'deworming' => 'Vermífugo', 'exam' => 'Exame', 'surgery' => 'Cirurgia',
        'prescription' => 'Receita', 'grooming' => 'Banho e tosa', 'note' => 'Anotação'];

    /** Tipos que exigem o profissional (permissão pet.records); banho/tosa e anotação, a equipe registra. */
    public const CLINICAL = ['consultation', 'vaccine', 'deworming', 'exam', 'surgery', 'prescription'];

    public const UPDATED_AT = null;

    protected $table = 'pet_records';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['body' => 'array', 'signature' => 'array', 'performed_on' => 'date', 'next_due_on' => 'date', 'reminder_sent_at' => 'datetime', 'created_at' => 'datetime'];
    }
}
