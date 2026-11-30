<?php

namespace App\Modules\Food\Models;

use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Reserva de mesa: data/hora, pessoas e mesa opcional; ao chegar o cliente, vira uma comanda (seated). */
class FoodReservation extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'food_reservations';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['people' => 'integer', 'reserved_for' => 'datetime'];
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(FoodTable::class, 'table_id');
    }
}
