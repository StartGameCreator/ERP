<?php

namespace App\Modules\Marketplace\Jobs;

use App\Modules\Marketplace\Models\MarketplaceLink;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Avisa o marketplace que produtos/estoque desta empresa mudaram (ele então ressincroniza o catálogo).
 * Único por empresa durante a janela de espera: várias alterações seguidas viram um aviso só.
 */
class NotifyMarketplace implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(public string $tenantId)
    {
        $this->delay(now()->addSeconds(config('marketplace.notify_delay_seconds')));
    }

    public function uniqueId(): string
    {
        return $this->tenantId;
    }

    public function uniqueFor(): int
    {
        return max(1, (int) config('marketplace.notify_delay_seconds'));
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(): void
    {
        $link = MarketplaceLink::query()->withoutGlobalScopes()->where('tenant_id', $this->tenantId)->where('active', true)->first();
        if ($link === null || ! $link->webhook_url) {
            return;
        }

        try {
            Http::timeout(10)->acceptJson()->post($link->webhook_url, [
                'event' => 'catalog.changed',
                'tenant_id' => $this->tenantId,
                'sent_at' => now()->toIso8601String(),
            ])->throw();
            $link->forceFill(['last_notified_at' => now(), 'last_error' => null])->save();
        } catch (Throwable $e) {
            $link->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 500)])->save();
            throw $e;
        }
    }
}
