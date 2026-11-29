<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Retenção (LGPD, ADR 0029): apaga dados técnicos vencidos — auditoria antiga, notificações lidas, avisos de pagamento
 * já processados e falhas de fila — e tira o contato (nome/telefone) de reservas antigas. Não toca em documentos fiscais
 * nem em prontuários (prazos legais próprios).
 */
class RetentionPurge extends Command
{
    protected $signature = 'erp:retention:purge {--dry-run : só conta, não apaga}';

    protected $description = 'Aplica a política de retenção de dados (LGPD)';

    public function handle(): int
    {
        $r = config('erp.retention');
        $dry = (bool) $this->option('dry-run');
        $counts = [];
        $db = DB::connection();

        $db->transaction(function () use ($db, $r, $dry, &$counts) {
            $auditBefore = now()->subDays($r['audit_days']);
            $db->statement("SELECT set_config('app.audit_purge_before', ?, true)", [$auditBefore->toIso8601String()]);
            $plans = [
                'auditoria' => $db->table('audit_logs')->where('occurred_at', '<', $auditBefore),
                'notificações lidas' => $db->table('notifications')->whereNotNull('read_at')->where('read_at', '<', now()->subDays($r['notifications_read_days'])),
                'avisos de pagamento processados' => $db->table('payment_webhooks')->whereNotNull('processed_at')->where('processed_at', '<', now()->subDays($r['webhooks_days'])),
                'falhas de fila' => $db->table('failed_jobs')->where('failed_at', '<', now()->subDays($r['failed_jobs_days'])),
            ];
            foreach ($plans as $label => $query) {
                $counts[$label] = $dry ? $query->count() : $query->delete();
            }
            $reservations = $db->table('food_reservations')->where('reserved_for', '<', now()->subDays($r['reservations_days']))->where('name', '!=', 'Reserva antiga')
                ->whereIn('status', ['seated', 'canceled', 'no_show']);
            $counts['contatos de reservas antigas'] = $dry ? $reservations->count() : $reservations->update(['name' => 'Reserva antiga', 'phone' => null, 'notes' => null, 'updated_at' => now()]);
        });

        foreach ($counts as $label => $n) {
            $this->line(sprintf('%s: %d', $label, $n));
        }
        $this->info($dry ? 'Simulação: nada foi apagado.' : 'Retenção aplicada.');

        return self::SUCCESS;
    }
}
