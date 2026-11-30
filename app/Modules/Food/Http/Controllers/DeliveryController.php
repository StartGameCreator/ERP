<?php

namespace App\Modules\Food\Http\Controllers;

use App\Modules\Food\Models\FoodTab;
use App\Modules\Food\Models\FoodTabItem;
use App\Modules\Food\Services\FoodService;
use App\Modules\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Quadro de pedidos de entrega e retirada: em andamento (pagos ou não) e os entregues hoje. */
class DeliveryController
{
    public function __construct(private FoodService $food) {}

    public function index(Request $request): JsonResponse
    {
        $branchId = $request->validate(['branch_id' => ['required', 'uuid']])['branch_id'];
        $tabs = FoodTab::query()->where('branch_id', $branchId)->whereIn('kind', ['delivery', 'takeout'])->where('status', '!=', 'canceled')
            ->where(fn ($q) => $q->where('delivery_status', '!=', 'delivered')->orWhere('delivered_at', '>=', today()))
            ->orderBy('opened_at')->get();
        $totals = FoodTabItem::query()->whereIn('tab_id', $tabs->pluck('id'))->where('status', '!=', 'canceled')
            ->selectRaw('tab_id, sum(round(quantity * unit_price_cents)) as total, count(*) filter (where status in (\'pending\', \'sent\', \'preparing\')) as kitchen')
            ->groupBy('tab_id')->get()->keyBy('tab_id');

        return ApiResponse::success($tabs->map(fn (FoodTab $t) => FoodController::tab($t) + [
            'items_cents' => (int) ($totals[$t->id]->total ?? 0), 'pending_kitchen' => (int) ($totals[$t->id]->kitchen ?? 0),
        ])->all());
    }

    public function advance(Request $request, string $id): JsonResponse
    {
        $driver = $request->validate(['driver' => ['nullable', 'string', 'max:80']])['driver'] ?? null;

        return ApiResponse::success(FoodController::tab($this->food->advanceDelivery(FoodTab::query()->findOrFail($id), $driver)));
    }
}
