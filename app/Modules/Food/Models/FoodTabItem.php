<?php

namespace App\Modules\Food\Models;

use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Item da comanda, com as opções escolhidas e a situação na produção (cozinha/bar). */
class FoodTabItem extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'food_tab_items';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['modifiers' => 'array', 'unit_price_cents' => 'integer', 'sent_at' => 'datetime', 'ready_at' => 'datetime'];
    }

    public function totalCents(): int
    {
        return (int) round((float) $this->quantity * $this->unit_price_cents);
    }
}
