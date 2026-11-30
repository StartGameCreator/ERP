<?php

namespace App\Console\Commands;

use App\Modules\Billing\Services\BillingService;
use Illuminate\Console\Command;

/** Rotina diária de cobrança: fim de teste grátis, faturas de novos períodos, atraso e suspensão. */
class BillingRun extends Command
{
    protected $signature = 'erp:billing:run';

    protected $description = 'Processa a cobrança: emite faturas, marca atrasos e suspende após a carência';

    public function handle(BillingService $billing): int
    {
        $stats = $billing->run();
        $this->info(sprintf(
            'Testes encerrados: %d · faturas emitidas: %d · em atraso: %d · suspensas: %d',
            $stats['trials_ended'], $stats['invoices'], $stats['past_due'], $stats['suspended'],
        ));

        return self::SUCCESS;
    }
}
