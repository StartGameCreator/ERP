<?php

namespace App\Modules\MasterData\Services;

use App\Modules\MasterData\Models\PriceTable;
use App\Modules\MasterData\Models\PriceTableItem;
use App\Modules\MasterData\Models\Product;
use Illuminate\Support\Carbon;

/**
 * Preço de venda de um item: o da tabela informada (ou da padrão), se vigente e com o item;
 * senão, o preço base do produto. Base para vendas/PDV (Fases 7 e 16–18).
 */
class PriceResolver
{
    /** @return array{price_cents: int, source: string, price_table_id: ?string} */
    public function priceFor(Product $product, ?PriceTable $table = null, ?Carbon $on = null): array
    {
        $on ??= now();
        $table ??= PriceTable::query()->where('is_default', true)->first();

        if ($table !== null && $table->isValidOn($on)) {
            $item = PriceTableItem::query()->where('price_table_id', $table->id)->where('product_id', $product->id)->first();
            if ($item !== null) {
                return ['price_cents' => $item->price_cents, 'source' => 'price_table', 'price_table_id' => $table->id];
            }
        }

        return ['price_cents' => $product->price_cents, 'source' => 'product', 'price_table_id' => null];
    }
}
