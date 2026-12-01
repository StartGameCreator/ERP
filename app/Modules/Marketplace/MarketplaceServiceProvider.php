<?php

namespace App\Modules\Marketplace;

use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Marketplace\Jobs\NotifyMarketplace;
use App\Modules\Marketplace\Models\MarketplaceLink;
use App\Modules\MasterData\Models\Product;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Throwable;

/** Integração com o marketplace: avisa quando estoque ou produtos de uma empresa vinculada mudam. */
class MarketplaceServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $notify = function (Model $model): void {
            $tenantId = $model->getAttribute('tenant_id');
            if ($tenantId && MarketplaceLink::query()->withoutGlobalScopes()->where('tenant_id', $tenantId)->where('active', true)->exists()) {
                // O aviso nunca pode atrapalhar a operação que o gerou (venda, ajuste de estoque...).
                DB::afterCommit(function () use ($tenantId): void {
                    try {
                        NotifyMarketplace::dispatch((string) $tenantId);
                    } catch (Throwable $e) {
                        report($e);
                    }
                });
            }
        };

        StockBalance::saved($notify);
        Product::saved($notify);
        Product::deleted($notify);
    }
}
