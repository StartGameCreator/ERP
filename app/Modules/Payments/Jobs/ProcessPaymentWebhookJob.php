<?php

namespace App\Modules\Payments\Jobs;

use App\Modules\Payments\Services\WebhookService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Processa um aviso de pagamento guardado. Falha de comunicação: a consulta de segurança (erp:payments:sync) cobre. */
class ProcessPaymentWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public string $webhookId) {}

    public function handle(WebhookService $webhooks): void
    {
        $webhooks->process($this->webhookId);
    }
}
