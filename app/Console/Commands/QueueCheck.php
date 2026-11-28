<?php

namespace App\Console\Commands;

use App\Modules\Shared\Jobs\HeartbeatJob;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class QueueCheck extends Command
{
    protected $signature = 'erp:queue:check {--timeout=20 : segundos de espera}';

    protected $description = 'Envia um job de teste à fila e confirma que o worker o processou';

    public function handle(): int
    {
        $token = (string) Str::uuid();
        $this->line('Conexão da fila: '.config('queue.default'));
        HeartbeatJob::dispatch($token);
        $this->line('Job enviado. Aguardando o worker…');

        $deadline = time() + (int) $this->option('timeout');
        while (time() < $deadline) {
            if (Cache::has('queue:heartbeat:'.$token)) {
                $this->info('OK: o worker processou o job.');

                return self::SUCCESS;
            }
            usleep(300_000);
        }

        $this->error('FALHA: nenhum worker processou o job. O worker está rodando? (bash scripts/iniciar.sh)');

        return self::FAILURE;
    }
}
