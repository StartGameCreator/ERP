<?php

namespace App\Console\Commands;

use App\Modules\Fiscal\Jobs\TransmitDocumentJob;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Rede de segurança da transmissão: a cada minuto, coloca na fila as notas assinadas, em contingência ou aguardando
 * recibo cuja próxima tentativa já venceu. A nota é "reservada" por 2 minutos para não ser enviada em dobro.
 */
class FiscalTransmitPending extends Command
{
    protected $signature = 'erp:fiscal:transmit {--limit=200}';

    protected $description = 'Envia à SEFAZ as notas pendentes (sem resposta, contingência, recibo a consultar)';

    public function handle(): int
    {
        $ids = DB::select("UPDATE fiscal_documents SET next_attempt_at = ?
            WHERE id IN (SELECT id FROM fiscal_documents WHERE status IN ('signed', 'contingency', 'processing')
                AND (next_attempt_at IS NULL OR next_attempt_at <= ?) ORDER BY issued_at LIMIT ?)
            RETURNING id", [now()->addMinutes(2), now(), (int) $this->option('limit')]);
        foreach ($ids as $row) {
            TransmitDocumentJob::dispatch($row->id);
        }
        $this->info(count($ids).' nota(s) na fila de envio.');

        return self::SUCCESS;
    }
}
