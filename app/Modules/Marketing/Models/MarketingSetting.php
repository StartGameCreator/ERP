<?php

namespace App\Modules\Marketing\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** IDs de marketing/rastreamento e verificações de propriedade de um nível (plataforma, revendedor ou empresa). RLS. */
class MarketingSetting extends Model
{
    use HasUuids;

    protected $table = 'marketing_settings';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['tags' => 'array', 'verifications' => 'array', 'consent' => 'array'];
    }
}
