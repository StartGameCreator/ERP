<?php

namespace App\Modules\MasterData\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/** Tabela de preço (varejo, atacado…) com vigência opcional. */
class PriceTable extends Model
{
    use Auditable, BelongsToTenant, HasUuids;

    protected $fillable = ['tenant_id', 'name', 'is_default', 'valid_from', 'valid_until', 'active'];

    protected function casts(): array
    {
        return ['is_default' => 'boolean', 'active' => 'boolean', 'valid_from' => 'date', 'valid_until' => 'date'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(PriceTableItem::class);
    }

    public function isValidOn(Carbon $date): bool
    {
        return $this->active
            && ($this->valid_from === null || $this->valid_from->lte($date))
            && ($this->valid_until === null || $this->valid_until->gte($date));
    }
}
