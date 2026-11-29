<?php

namespace App\Modules\Food\Services;

use App\Modules\Food\Models\FoodReservation;
use App\Modules\Food\Models\FoodTab;
use App\Modules\Food\Models\FoodTable;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Reservas: agendar, alterar, acomodar (abre a comanda na mesa), cancelar e marcar não comparecimento. */
class ReservationService
{
    /** Janela em que outra reserva ocupa a mesma mesa (antes e depois do horário). */
    private const TABLE_WINDOW_MINUTES = 120;

    public function __construct(private FoodService $food) {}

    /** @param  array{table_id?: ?string, name: string, phone?: ?string, people: int, reserved_for: string, notes?: ?string}  $data */
    public function save(Tenant $tenant, Branch $branch, array $data, ?FoodReservation $reservation = null): FoodReservation
    {
        if ($reservation !== null && $reservation->status !== 'booked') {
            throw ValidationException::withMessages(['reservation' => 'Só é possível alterar reservas ainda não atendidas.']);
        }
        $when = Carbon::parse($data['reserved_for']);
        $tableId = $data['table_id'] ?? null;
        if ($tableId !== null) {
            $table = FoodTable::query()->where('branch_id', $branch->id)->where('active', true)->find($tableId)
                ?? throw ValidationException::withMessages(['table_id' => 'Mesa não encontrada nesta filial.']);
            if ($table->seats > 0 && $data['people'] > $table->seats) {
                throw ValidationException::withMessages(['people' => "A mesa {$table->number} tem {$table->seats} lugares."]);
            }
            $clash = FoodReservation::query()->where('table_id', $tableId)->where('status', 'booked')
                ->when($reservation, fn ($q) => $q->whereKeyNot($reservation->id))
                ->whereBetween('reserved_for', [$when->copy()->subMinutes(self::TABLE_WINDOW_MINUTES), $when->copy()->addMinutes(self::TABLE_WINDOW_MINUTES)])->first();
            if ($clash) {
                throw ValidationException::withMessages(['table_id' => "A mesa {$table->number} já está reservada para {$clash->name} às {$clash->reserved_for->format('H:i')}."]);
            }
        }
        $values = [
            'table_id' => $tableId, 'name' => mb_substr(trim($data['name']), 0, 120), 'phone' => $data['phone'] ?? null, 'people' => $data['people'],
            'reserved_for' => $when, 'notes' => $data['notes'] ?? null,
        ];
        if ($reservation === null) {
            return FoodReservation::create($values + ['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'status' => 'booked', 'user_id' => Auth::id()]);
        }
        $reservation->forceFill($values)->save();

        return $reservation;
    }

    /** O cliente chegou: abre a comanda na mesa (a da reserva ou a escolhida agora) com o nome e o número de pessoas. */
    public function seat(Tenant $tenant, FoodReservation $reservation, ?string $tableId): FoodTab
    {
        $this->ensureBooked($reservation);
        $tableId ??= $reservation->table_id;

        return DB::transaction(function () use ($tenant, $reservation, $tableId) {
            $tab = $this->food->open($tenant, Branch::query()->findOrFail($reservation->branch_id), $tableId, $reservation->name, $reservation->people);
            $reservation->forceFill(['status' => 'seated', 'tab_id' => $tab->id, 'table_id' => $tableId])->save();

            return $tab;
        });
    }

    /** Cancela (cliente desistiu) ou marca que não compareceu. */
    public function finish(FoodReservation $reservation, string $status): FoodReservation
    {
        $this->ensureBooked($reservation);
        $reservation->forceFill(['status' => $status])->save();

        return $reservation;
    }

    private function ensureBooked(FoodReservation $reservation): void
    {
        if ($reservation->status !== 'booked') {
            throw ValidationException::withMessages(['reservation' => 'Esta reserva já foi atendida, cancelada ou marcada como não comparecimento.']);
        }
    }
}
