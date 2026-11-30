<?php

namespace App\Console\Commands;

use App\Modules\Payments\Models\PaymentCharge;
use App\Modules\Payments\Services\ChargeService;
use Illuminate\Console\Command;

/**
 * Consulta de segurança do HUB de pagamentos: confere no provedor as cobranças pendentes cuja próxima consulta
 * venceu (caso um aviso tenha se perdido ou o servidor não seja público, como em desenvolvimento).
 */
class PaymentsSync extends Command
{
    protected $signature = 'erp:payments:sync {--limit=200}';

    protected $description = 'Confere no provedor as cobranças pendentes (Pix, boleto, link) e dá baixa nas pagas';

    public function handle(ChargeService $charges): int
    {
        $pending = PaymentCharge::query()->where('status', 'pending')
            ->where(fn ($q) => $q->whereNull('next_check_at')->orWhere('next_check_at', '<=', now()))
            ->orderBy('next_check_at')->limit((int) $this->option('limit'))->get();
        $paid = 0;
        foreach ($pending as $charge) {
            $paid += $charges->refresh($charge)->status === 'paid' ? 1 : 0;
        }
        $this->info("{$pending->count()} cobrança(s) consultada(s), {$paid} paga(s).");

        return self::SUCCESS;
    }
}
