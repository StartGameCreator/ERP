<?php

namespace App\Modules\Finance;

use App\Modules\Finance\Services\FinanceDefaults;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Support\ServiceProvider;

/** Financeiro (Fase 8). Toda empresa nova nasce com o plano de contas padrão e a conta "Caixa". */
class FinanceServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Tenant::created(fn (Tenant $tenant) => app(FinanceDefaults::class)->seed($tenant));
    }
}
