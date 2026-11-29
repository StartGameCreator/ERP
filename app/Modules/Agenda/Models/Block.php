<?php

namespace App\Modules\Agenda\Models;

use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Folga, férias ou bloqueio pontual do profissional. */
class Block extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'agenda_blocks';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime'];
    }
}
