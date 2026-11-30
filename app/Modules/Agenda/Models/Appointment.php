<?php

namespace App\Modules\Agenda\Models;

use App\Modules\MasterData\Models\Product;
use App\Modules\Pet\Models\Pet;
use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Agendamento: cliente, serviço, profissional, horário, preço e situação; vira venda no atendimento. */
class Appointment extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'agenda_appointments';

    protected $guarded = ['id'];

    public const STATUSES = ['booked', 'confirmed', 'arrived', 'in_service', 'ready', 'done', 'canceled', 'no_show'];

    /** Situações que ocupam o horário do profissional. */
    public const ACTIVE = ['booked', 'confirmed', 'arrived', 'in_service', 'ready', 'done'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'price_cents' => 'integer', 'reminder_sent_at' => 'datetime', 'ready_at' => 'datetime'];
    }

    public function professional(): BelongsTo
    {
        return $this->belongsTo(Professional::class, 'professional_id');
    }

    /** Pet atendido (módulo Pet). */
    public function pet(): BelongsTo
    {
        return $this->belongsTo(Pet::class, 'pet_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }
}
