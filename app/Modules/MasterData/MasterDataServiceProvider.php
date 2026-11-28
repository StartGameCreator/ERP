<?php

namespace App\Modules\MasterData;

use App\Modules\MasterData\Services\MasterDataDefaults;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Support\ServiceProvider;

/** Cadastros-base (Fase 6). Toda empresa nova já nasce com o cadastro padrão. */
class MasterDataServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Tenant::created(fn (Tenant $tenant) => app(MasterDataDefaults::class)->seed($tenant));
    }
}
