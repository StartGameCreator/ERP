<?php

namespace App\Modules\Food\Http\Controllers;

use App\Modules\Food\Models\FoodTab;
use App\Modules\Food\Models\FoodTabItem;
use App\Modules\Food\Services\FoodService;
use App\Modules\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Tela da produção (KDS): itens enviados à estação (cozinha, bar…) e ainda não entregues, do mais antigo ao mais
 * novo, com mesa/comanda, opções e observação; cada toque avança a situação.
 */
class KitchenController
{
    public function __construct(private FoodService $food) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['branch_id' => ['required', 'uuid'], 'station' => ['nullable', 'string', 'max:20']]);
        $items = FoodTabItem::query()->join('food_tabs as t', 't.id', '=', 'food_tab_items.tab_id')->leftJoin('food_tables as m', 'm.id', '=', 't.table_id')
            ->where('t.branch_id', $data['branch_id'])->where('t.status', 'open')->whereIn('food_tab_items.status', ['sent', 'preparing', 'ready'])
            ->when($data['station'] ?? null, fn ($q, $s) => $q->where('food_tab_items.station', $s))
            ->orderBy('food_tab_items.sent_at')->limit(300)
            ->get(['food_tab_items.*', 't.number as tab_number', 't.label as tab_label', 'm.number as table_number']);
        $stations = FoodTabItem::query()->join('food_tabs as t', 't.id', '=', 'food_tab_items.tab_id')->where('t.branch_id', $data['branch_id'])
            ->distinct()->orderBy('station')->pluck('food_tab_items.station');

        return ApiResponse::success([
            'stations' => $stations->merge(['cozinha'])->unique()->sort()->values()->all(),
            'items' => $items->map(fn ($i) => [
                'id' => $i->id, 'description' => $i->description, 'quantity' => (string) $i->quantity, 'modifiers' => $i->modifiers, 'notes' => $i->notes,
                'station' => $i->station, 'status' => $i->status, 'sent_at' => $i->sent_at?->toIso8601String(),
                'tab' => ['number' => $i->tab_number, 'label' => $i->tab_label, 'table_number' => $i->table_number],
            ])->all(),
        ]);
    }

    public function advance(string $itemId): JsonResponse
    {
        $item = FoodTabItem::query()->findOrFail($itemId);
        abort_unless(FoodTab::query()->whereKey($item->tab_id)->where('status', 'open')->exists(), 422, 'Comanda já encerrada.');

        return ApiResponse::success($this->food->advance($item)->only(['id', 'status']));
    }
}
