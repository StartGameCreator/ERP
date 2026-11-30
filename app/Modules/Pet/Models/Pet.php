<?php

namespace App\Modules\Pet\Models;

use App\Modules\MasterData\Models\Person;
use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Pet do tutor (pessoa do cadastro). */
class Pet extends Model
{
    use BelongsToTenant, HasUuids;

    public const SPECIES = ['dog' => 'Cão', 'cat' => 'Gato', 'bird' => 'Ave', 'rodent' => 'Roedor', 'reptile' => 'Réptil', 'other' => 'Outro'];

    public const SIZES = ['small' => 'Pequeno', 'medium' => 'Médio', 'large' => 'Grande', 'giant' => 'Gigante'];

    protected $table = 'pets';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['birth_date' => 'date', 'deceased_on' => 'date', 'neutered' => 'boolean', 'weight_kg' => 'decimal:2'];
    }

    public function tutor(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'tutor_id');
    }
}
