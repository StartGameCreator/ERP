<?php

namespace App\Modules\Food\Http\Controllers;

use App\Modules\Food\Models\FoodReservation;
use App\Modules\Food\Services\ReservationService;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** Reservas de mesa por dia: listar, agendar, alterar, acomodar, cancelar e não comparecimento. */
class ReservationController
{
    public function __construct(private ReservationService $reservations, private TenantContext $context) {}

    public function index(Request $request): JsonResponse
    {
        // O dia pode vir como data (fuso do servidor) ou como intervalo from/to (o navegador manda o dia no fuso local).
        $data = $request->validate(['branch_id' => ['required', 'uuid'], 'date' => ['nullable', 'date_format:Y-m-d'],
            'from' => ['nullable', 'required_with:to', 'date'], 'to' => ['nullable', 'date', 'after:from']]);
        $day = Carbon::parse($data['date'] ?? today()->toDateString());
        $range = isset($data['from']) ? [Carbon::parse($data['from']), Carbon::parse($data['to'])] : [$day->copy()->startOfDay(), $day->copy()->endOfDay()];

        return ApiResponse::success(FoodReservation::query()->with('table')->where('branch_id', $data['branch_id'])
            ->whereBetween('reserved_for', $range)->orderBy('reserved_for')->get()
            ->map(fn (FoodReservation $r) => self::present($r))->all());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, true);
        $reservation = $this->reservations->save($this->context->tenant(), Branch::query()->findOrFail($data['branch_id']), $data);

        return ApiResponse::success(self::present($reservation->load('table')), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $reservation = FoodReservation::query()->findOrFail($id);
        $data = $this->validated($request, false);
        $reservation = $this->reservations->save($this->context->tenant(), Branch::query()->findOrFail($reservation->branch_id), $data, $reservation);

        return ApiResponse::success(self::present($reservation->load('table')));
    }

    public function seat(Request $request, string $id): JsonResponse
    {
        $tableId = $request->validate(['table_id' => ['nullable', 'uuid']])['table_id'] ?? null;
        $tab = $this->reservations->seat($this->context->tenant(), FoodReservation::query()->findOrFail($id), $tableId);

        return ApiResponse::success(['tab_id' => $tab->id, 'number' => $tab->number], 201);
    }

    public function finish(Request $request, string $id): JsonResponse
    {
        $status = $request->validate(['status' => ['required', Rule::in(['canceled', 'no_show'])]])['status'];

        return ApiResponse::success(self::present($this->reservations->finish(FoodReservation::query()->findOrFail($id), $status)->load('table')));
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $creating): array
    {
        return $request->validate([
            'branch_id' => [$creating ? 'required' : 'nullable', 'uuid'], 'table_id' => ['nullable', 'uuid'], 'name' => ['required', 'string', 'min:2', 'max:120'],
            'phone' => ['nullable', 'string', 'max:20'], 'people' => ['required', 'integer', 'between:1,99'], 'reserved_for' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);
    }

    /** @return array<string, mixed> */
    private static function present(FoodReservation $r): array
    {
        return $r->only(['id', 'branch_id', 'table_id', 'name', 'phone', 'people', 'status', 'notes', 'tab_id'])
            + ['reserved_for' => $r->reserved_for->toIso8601String(), 'table' => $r->table?->only(['id', 'number', 'name'])];
    }
}
