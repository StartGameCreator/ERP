<?php

namespace App\Modules\Fiscal\Services;

use App\Modules\Audit\Services\AuditService;
use App\Modules\Fiscal\Models\FiscalDocument;
use App\Modules\Fiscal\Models\FiscalDocumentEvent;
use App\Modules\Fiscal\Models\FiscalEmitter;
use App\Modules\Fiscal\Sefaz\SefazClient;
use App\Modules\Fiscal\Sefaz\SefazResponse;
use App\Modules\Fiscal\Sefaz\SefazUnavailable;
use App\Modules\Tenants\Models\Branch;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Eventos e serviços da SEFAZ pedidos pelo usuário (Fase 9.4B): cancelamento, carta de correção, inutilização de
 * números, status do serviço e entrada/saída de contingência.
 */
class DocumentEvents
{
    /** Prazo do cancelamento depois da autorização (regra geral do MOC; conferir a UF): NF-e 24 h, NFC-e 30 min. */
    public const CANCEL_MINUTES = [55 => 1440, 65 => 30];

    public function __construct(private SefazClient $sefaz, private EmitterService $emitters) {}

    public function cancel(FiscalDocument $doc, string $justification): FiscalDocument
    {
        if ($doc->status !== 'authorized') {
            throw ValidationException::withMessages(['document' => $doc->status === 'contingency'
                ? 'A nota em contingência ainda não foi autorizada: aguarde o envio à SEFAZ para cancelar.'
                : 'Só é possível cancelar nota autorizada.']);
        }
        $limit = $doc->authorized_at?->copy()->addMinutes(self::CANCEL_MINUTES[$doc->model]);
        if ($limit !== null && $limit->isPast()) {
            throw ValidationException::withMessages(['document' => 'Prazo de cancelamento encerrado ('.($doc->model === 65 ? '30 minutos' : '24 horas').
                ' da autorização). Faça a devolução da mercadoria com nota de entrada.']);
        }
        $result = $this->call(fn (FiscalEmitter $e) => $this->sefaz->cancel($e, $doc->model, $doc->access_key, (string) $doc->protocol, $justification), $doc->branch_id);
        $event = $this->record($doc, 'cancel', 1, ['justification' => $justification], $result);
        if (! in_array((string) $event->status_code, SefazResponse::EVENT_OK, true)) {
            throw ValidationException::withMessages(['document' => "Cancelamento recusado pela SEFAZ: [{$event->status_code}] {$event->status_message}"]);
        }
        $doc->forceFill(['status' => 'canceled', 'canceled_at' => now(), 'status_code' => $event->status_code, 'status_message' => $event->status_message])->save();
        AuditService::record('fiscal_document.canceled', $doc, [], ['justification' => $justification]);

        return $doc;
    }

    public function correction(FiscalDocument $doc, string $text): FiscalDocumentEvent
    {
        if ($doc->model !== 55 || $doc->status !== 'authorized') {
            throw ValidationException::withMessages(['document' => 'Carta de correção só para NF-e autorizada (não existe para NFC-e).']);
        }
        $sequence = FiscalDocumentEvent::query()->where('document_id', $doc->id)->where('type', 'correction')->where('status', 'done')->count() + 1;
        if ($sequence > 20) {
            throw ValidationException::withMessages(['document' => 'Limite de 20 cartas de correção por nota atingido.']);
        }
        $result = $this->call(fn (FiscalEmitter $e) => $this->sefaz->correction($e, $doc->access_key, $text, $sequence), $doc->branch_id);
        $event = $this->record($doc, 'correction', $sequence, ['text' => $text], $result);
        if (! in_array((string) $event->status_code, SefazResponse::EVENT_OK, true)) {
            throw ValidationException::withMessages(['document' => "Carta de correção recusada pela SEFAZ: [{$event->status_code}] {$event->status_message}"]);
        }

        return $event;
    }

    /** Inutiliza uma faixa de números de uma série (número pulado ou nota rejeitada que não será reenviada). @return array<string, mixed> */
    public function void(Branch $branch, int $model, int $series, int $from, int $to, string $justification): array
    {
        $used = FiscalDocument::query()->where('branch_id', $branch->id)->where('model', $model)->where('series', $series)
            ->whereBetween('number', [$from, $to])->whereNotIn('status', ['rejected'])->pluck('number');
        if ($used->isNotEmpty()) {
            throw ValidationException::withMessages(['number_from' => 'A faixa tem nota emitida (nº '.$used->implode(', ').'): só números não usados podem ser inutilizados.']);
        }
        $emitter = $this->emitters->for($branch);
        $next = $model === 65 ? $emitter->nfce_next_number : $emitter->nfe_next_number;
        $currentSeries = $model === 65 ? $emitter->nfce_series : $emitter->nfe_series;
        if ($series === $currentSeries && $to >= $next) {
            throw ValidationException::withMessages(['number_to' => "O próximo número da série é {$next}: inutilize só números anteriores a ele (ou ajuste a numeração)."]);
        }
        $result = $this->call(fn (FiscalEmitter $e) => $this->sefaz->void($e, $model, $series, $from, $to, $justification), $branch->id);
        $response = new SefazResponse($result['response']);
        $info = $response->eventResult();
        $code = $info['code'] ?? $response->code();
        $ok = $code === '102';
        $values = ['status' => $ok ? 'voided' : 'refused', 'status_code' => is_numeric($code) ? (int) $code : null, 'status_message' => mb_substr($info['message'] ?? $response->message(), 0, 255),
            'protocol' => $info['protocol'] ?? null, 'response_xml' => $result['proc'] ?? $result['response'], 'user_id' => Auth::id(), 'updated_at' => now()];
        $pending = DB::table('fiscal_number_gaps')->where('branch_id', $branch->id)->where('model', $model)->where('series', $series)
            ->where('status', 'pending')->where('number_from', '>=', $from)->where('number_to', '<=', $to);
        if ($ok) {
            $pending->delete();
        }
        $id = (string) Str::uuid();
        DB::table('fiscal_number_gaps')->insert($values + ['id' => $id, 'tenant_id' => $branch->tenant_id, 'branch_id' => $branch->id, 'model' => $model, 'series' => $series,
            'number_from' => $from, 'number_to' => $to, 'reason' => mb_substr($justification, 0, 255), 'created_at' => now()]);
        if (! $ok) {
            throw ValidationException::withMessages(['number_from' => "Inutilização recusada pela SEFAZ: [{$code}] {$values['status_message']}"]);
        }
        AuditService::record('fiscal_numbers.voided', null, [], ['branch_id' => $branch->id, 'model' => $model, 'series' => $series, 'from' => $from, 'to' => $to]);

        return (array) DB::table('fiscal_number_gaps')->where('id', $id)->first(['id', 'model', 'series', 'number_from', 'number_to', 'status', 'protocol', 'status_message']);
    }

    /** @return array{online: bool, code: string, message: string, suggestion: ?string} */
    public function status(Branch $branch, int $model): array
    {
        $emitter = $this->emitters->for($branch);
        $type = $model === 55 && in_array($emitter->contingency_type, [6, 7], true) ? $emitter->contingency_type : 1;
        try {
            $response = new SefazResponse($this->sefaz->status($emitter, $model, $type)['response']);
            [$code, $message] = [$response->code(), $response->message()];
        } catch (SefazUnavailable $e) {
            [$code, $message] = ['', $e->getMessage()];
        }
        $online = $code === '107';

        return ['online' => $online, 'code' => $code, 'message' => $message, 'suggestion' => $online ? null : ($model === 65
            ? 'A SEFAZ não está respondendo: as NFC-e saem em contingência off-line automaticamente, ou ative o modo off-line.'
            : 'A SEFAZ não está respondendo: ative a contingência (SVC ou EPEC) para continuar emitindo NF-e.')];
    }

    /**
     * Entra em contingência. NF-e: SVC (a UF define SVC-AN ou SVC-RS) ou EPEC. NFC-e: off-line.
     */
    public function activateContingency(Branch $branch, int $model, string $mode, string $reason): FiscalEmitter
    {
        $emitter = $this->emitters->for($branch);
        if ($model === 65) {
            if ($mode !== 'offline') {
                throw ValidationException::withMessages(['mode' => 'Para NFC-e a contingência é a off-line.']);
            }
            $emitter->forceFill(['nfce_offline_since' => now(), 'nfce_offline_reason' => $reason])->save();
        } else {
            $type = match ($mode) {
                'svc' => in_array($branch->uf, ['AM', 'BA', 'GO', 'MA', 'MS', 'MT', 'PE', 'PR'], true) ? 7 : 6, // SVC-RS : SVC-AN
                'epec' => 4,
                default => throw ValidationException::withMessages(['mode' => 'Para NF-e a contingência é SVC ou EPEC.']),
            };
            $emitter->forceFill(['contingency_type' => $type, 'contingency_reason' => $reason, 'contingency_started_at' => now()])->save();
        }
        AuditService::record('fiscal_contingency.activated', null, [], ['branch_id' => $branch->id, 'model' => $model, 'mode' => $mode, 'reason' => $reason]);

        return $emitter;
    }

    public function deactivateContingency(Branch $branch, int $model): FiscalEmitter
    {
        $emitter = $this->emitters->for($branch);
        $emitter->forceFill($model === 65 ? ['nfce_offline_since' => null, 'nfce_offline_reason' => null]
            : ['contingency_type' => null, 'contingency_reason' => null, 'contingency_started_at' => null])->save();
        AuditService::record('fiscal_contingency.deactivated', null, [], ['branch_id' => $branch->id, 'model' => $model]);

        return $emitter;
    }

    /** @param  callable(FiscalEmitter): array{request: string, response: string, proc: ?string}  $operation */
    private function call(callable $operation, string $branchId): array
    {
        $emitter = FiscalEmitter::query()->with('branch')->where('branch_id', $branchId)->firstOrFail();
        try {
            return $operation($emitter);
        } catch (SefazUnavailable $e) {
            throw ValidationException::withMessages(['document' => 'A SEFAZ não respondeu. Tente de novo em alguns minutos. ('.$e->getMessage().')']);
        }
    }

    /** @param  array{request: string, response: string, proc: ?string}  $result */
    private function record(FiscalDocument $doc, string $type, int $sequence, array $payload, array $result): FiscalDocumentEvent
    {
        $response = new SefazResponse($result['response']);
        $info = $response->eventResult();

        return FiscalDocumentEvent::query()->create([
            'tenant_id' => $doc->tenant_id, 'document_id' => $doc->id, 'type' => $type, 'sequence' => $sequence, 'payload' => $payload,
            'request_xml' => $result['request'], 'response_xml' => $result['proc'] ?? $result['response'],
            'status' => in_array($info['code'] ?? '', SefazResponse::EVENT_OK, true) ? 'done' : 'refused',
            'status_code' => (int) ($info['code'] ?? $response->code()), 'status_message' => mb_substr($info['message'] ?? $response->message(), 0, 255),
            'protocol' => $info['protocol'] ?? null, 'user_id' => Auth::id(),
        ]);
    }
}
