<?php

namespace App\Modules\Clinic\Models;

use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Registro do prontuário (imutável: correção é um adendo). Conteúdo e assinatura criptografados.
 *
 * body por tipo: anamnesis/evolution/addendum {text}; prescription {items: [{medication, dosage, instructions}], text?};
 * certificate {days, text, cid?}; exam_request {items: [string], text?}.
 */
class ClinicalRecord extends Model
{
    use BelongsToTenant, HasUuids;

    public const KINDS = ['anamnesis' => 'Anamnese', 'evolution' => 'Evolução', 'prescription' => 'Receita', 'certificate' => 'Atestado',
        'exam_request' => 'Pedido de exames', 'addendum' => 'Adendo'];

    public const UPDATED_AT = null;

    protected $table = 'clinic_records';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['body' => 'encrypted:array', 'signature' => 'encrypted:array', 'created_at' => 'datetime'];
    }

    public function addenda(): HasMany
    {
        return $this->hasMany(self::class, 'amends_id')->orderBy('created_at');
    }
}
