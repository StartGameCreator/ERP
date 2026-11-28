<?php

namespace App\Modules\Trade\Services;

use App\Modules\Trade\Models\PurchaseOrder;
use App\Modules\Trade\Models\ReturnItem;
use App\Modules\Trade\Models\SalesOrder;

/** Quantidades já devolvidas por produto (para limitar novas devoluções). */
final class ReturnedQuantities
{
    /** @return array<string,string> product_id → quantidade */
    public static function forSale(SalesOrder $order): array
    {
        return self::sum('sales_order_id', $order->id);
    }

    /** @return array<string,string> */
    public static function forPurchase(PurchaseOrder $order): array
    {
        return self::sum('purchase_order_id', $order->id);
    }

    /** @return array<string,string> */
    private static function sum(string $column, string $id): array
    {
        return ReturnItem::query()
            ->join('returns', 'returns.id', '=', 'return_items.return_id')
            ->where("returns.{$column}", $id)
            ->groupBy('return_items.product_id')
            ->selectRaw('return_items.product_id, sum(return_items.quantity) as qty')
            ->pluck('qty', 'product_id')
            ->map(fn ($q) => bcadd((string) $q, '0', 3))
            ->all();
    }
}
