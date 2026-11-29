<?php

namespace App\Modules\Food\Models;

use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Comanda: itens lançados por garçons/caixa até o fechamento da conta (que vira uma venda do PDV). */
class FoodTab extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'food_tabs';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['number' => 'integer', 'people' => 'integer', 'opened_at' => 'datetime', 'closed_at' => 'datetime', 'address' => 'array',
            'delivery_fee_cents' => 'integer', 'dispatched_at' => 'datetime', 'delivered_at' => 'datetime'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(FoodTabItem::class, 'tab_id')->orderBy('created_at');
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(FoodTable::class, 'table_id');
    }
}
