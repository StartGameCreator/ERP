<?php

use App\Modules\Finance\FinanceServiceProvider;
use App\Modules\Marketplace\MarketplaceServiceProvider;
use App\Modules\MasterData\MasterDataServiceProvider;
use App\Modules\Shared\SharedServiceProvider;
use App\Modules\Tenants\TenantsServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    SharedServiceProvider::class,
    TenantsServiceProvider::class,
    MasterDataServiceProvider::class,
    FinanceServiceProvider::class,
    MarketplaceServiceProvider::class,
];
