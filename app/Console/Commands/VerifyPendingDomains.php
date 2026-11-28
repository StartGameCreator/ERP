<?php

namespace App\Console\Commands;

use App\Modules\Tenants\Models\Domain;
use App\Modules\Tenants\Services\DomainVerifier;
use Illuminate\Console\Command;

/** Confere no DNS os domínios ainda não verificados (agendado de hora em hora). */
class VerifyPendingDomains extends Command
{
    protected $signature = 'erp:domains:verify';

    protected $description = 'Verifica no DNS (registro TXT) os domínios pendentes dos revendedores';

    public function handle(DomainVerifier $verifier): int
    {
        $verified = 0;
        Domain::withoutGlobalScopes()->whereNull('verified_at')->orderBy('created_at')->each(function (Domain $domain) use ($verifier, &$verified) {
            if ($verifier->check($domain)) {
                $verified++;
                $this->info("Verificado: {$domain->hostname}");
            }
        });
        $this->line("Domínios verificados nesta rodada: {$verified}.");

        return self::SUCCESS;
    }
}
