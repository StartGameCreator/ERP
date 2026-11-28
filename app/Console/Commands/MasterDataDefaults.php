<?php

namespace App\Console\Commands;

use App\Modules\MasterData\Services\MasterDataDefaults as Defaults;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Console\Command;

/** Cria o cadastro padrão (unidades, formas/condições de pagamento, tabela "Varejo") nas empresas que ainda não o têm. */
class MasterDataDefaults extends Command
{
    protected $signature = 'erp:master-data:defaults';

    protected $description = 'Cria o cadastro padrão nas empresas existentes (idempotente)';

    public function handle(Defaults $defaults): int
    {
        $count = 0;
        Tenant::withoutGlobalScopes()->each(function (Tenant $tenant) use ($defaults, &$count) {
            $defaults->seed($tenant);
            $count++;
        });
        $this->info("Empresas verificadas: {$count}.");

        return self::SUCCESS;
    }
}
