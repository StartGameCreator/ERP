<?php

namespace App\Modules\Shared\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/** Job de verificação: o worker marca no cache que processou a mensagem (usado por erp:queue:check). */
class HeartbeatJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public string $token) {}

    public function handle(): void
    {
        Cache::put('queue:heartbeat:'.$this->token, now()->toIso8601String(), 120);
    }
}
