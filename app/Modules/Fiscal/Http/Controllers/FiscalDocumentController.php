<?php

namespace App\Modules\Fiscal\Http\Controllers;

use App\Modules\Fiscal\Models\FiscalDocument;
use App\Modules\Fiscal\Models\FiscalDocumentEvent;
use App\Modules\Fiscal\Nfse\NfseIssuer;
use App\Modules\Fiscal\Services\DanfeRenderer;
use App\Modules\Fiscal\Services\DocumentEvents;
use App\Modules\Fiscal\Services\DocumentIssuer;
use App\Modules\Fiscal\Services\DocumentTransmitter;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Trade\Models\SalesOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Notas fiscais eletrônicas: emitir a partir do pedido faturado, enviar/consultar na SEFAZ, cancelar, carta de correção, XML e DANFE. */
class FiscalDocumentController
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(FiscalDocument::STATUSES))],
            'model' => ['nullable', Rule::in([55, 65, 99])],
            'sales_order_id' => ['nullable', 'uuid'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $page = FiscalDocument::query()->with('branch:id,name')
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($data['model'] ?? null, fn ($q, $m) => $q->where('model', $m))
            ->when($data['sales_order_id'] ?? null, fn ($q, $id) => $q->where('source_type', 'sales_order')->where('source_id', $id))
            ->orderByDesc('issued_at')->paginate($data['per_page'] ?? 25);

        return ApiResponse::paginated($page, $page->getCollection()->map(self::present(...))->all());
    }

    public function show(string $id): JsonResponse
    {
        $document = FiscalDocument::query()->with(['branch:id,name', 'events'])->findOrFail($id);

        return ApiResponse::success(self::present($document) + [
            'events' => $document->events->map(fn ($e) => $e->only(['id', 'type', 'sequence', 'payload', 'status', 'status_code', 'status_message', 'protocol']) + ['created_at' => $e->created_at?->toIso8601String()])->all(),
        ]);
    }

    /** NF-e (55), NFC-e (65) ou NFS-e (99): a NFS-e pode gerar mais de uma nota (uma por código de serviço). */
    public function store(Request $request, DocumentIssuer $issuer, NfseIssuer $nfse): JsonResponse
    {
        $data = $request->validate([
            'sales_order_id' => ['required', 'uuid'],
            'model' => ['required', 'integer', Rule::in([55, 65, NfseIssuer::MODEL])],
        ]);
        $order = SalesOrder::query()->with(['customer', 'branch'])->findOrFail($data['sales_order_id']);
        if ((int) $data['model'] === NfseIssuer::MODEL) {
            $documents = $nfse->fromSalesOrder($order);

            return ApiResponse::success(array_map(fn ($d) => self::present($d->load('branch:id,name')), $documents), 201);
        }

        return ApiResponse::success(self::present($issuer->fromSalesOrder($order, (int) $data['model'])->load('branch:id,name')), 201);
    }

    /** Envia de novo agora (sem esperar a próxima tentativa agendada) ou consulta o recibo. */
    public function transmit(string $id, DocumentTransmitter $transmitter, NfseIssuer $nfse): JsonResponse
    {
        $document = FiscalDocument::query()->findOrFail($id);
        if (! in_array($document->status, ['signed', 'contingency', 'processing'], true)) {
            throw ValidationException::withMessages(['document' => 'Esta nota não está pendente de envio.']);
        }
        $sent = $document->model === NfseIssuer::MODEL ? $nfse->transmit($document) : $transmitter->transmit($document);

        return ApiResponse::success(self::present($sent->load('branch:id,name')));
    }

    /** Consulta a situação na SEFAZ pela chave (corrige a nota se a SEFAZ tiver outro resultado). */
    public function consult(string $id, DocumentTransmitter $transmitter): JsonResponse
    {
        return ApiResponse::success(self::present($transmitter->consult(FiscalDocument::query()->findOrFail($id))->load('branch:id,name')));
    }

    public function cancel(Request $request, string $id, DocumentEvents $events, NfseIssuer $nfse): JsonResponse
    {
        $data = $request->validate(['justification' => ['required', 'string', 'min:15', 'max:255'], 'reason' => ['nullable', Rule::in(array_keys(NfseIssuer::CANCEL_REASONS))]],
            ['justification.min' => 'A justificativa precisa ter pelo menos 15 caracteres (exigência da SEFAZ).']);
        $document = FiscalDocument::query()->findOrFail($id);
        if ($document->model === NfseIssuer::MODEL) {
            return ApiResponse::success(self::present($nfse->cancel($document, $data['reason'] ?? '1', $data['justification'])->load('branch:id,name')));
        }

        return ApiResponse::success(self::present($events->cancel(FiscalDocument::query()->findOrFail($id), $data['justification'])->load('branch:id,name')));
    }

    public function correction(Request $request, string $id, DocumentEvents $events): JsonResponse
    {
        $data = $request->validate(['text' => ['required', 'string', 'min:15', 'max:1000']],
            ['text.min' => 'A correção precisa ter pelo menos 15 caracteres (exigência da SEFAZ).']);
        $event = $events->correction(FiscalDocument::query()->findOrFail($id), $data['text']);

        return ApiResponse::success(['id' => $event->id, 'sequence' => $event->sequence, 'protocol' => $event->protocol, 'status_message' => $event->status_message], 201);
    }

    /** XML do evento (cancelamento, carta de correção, EPEC) para guardar ou enviar ao destinatário. */
    public function eventXml(string $id, string $eventId): Response
    {
        $event = FiscalDocumentEvent::query()->where('document_id', $id)->findOrFail($eventId);

        return response((string) $event->response_xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"evento-{$event->type}-{$event->sequence}.xml\"",
        ]);
    }

    /** XML autorizado (nfeProc) quando houver; senão o assinado. */
    public function xml(string $id): Response
    {
        $document = FiscalDocument::query()->findOrFail($id);

        return response($document->authorized_xml ?? $document->xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$document->access_key}.xml\"",
        ]);
    }

    public function danfe(string $id, DanfeRenderer $renderer, NfseIssuer $nfse): Response
    {
        $document = FiscalDocument::query()->findOrFail($id);
        if ($document->model === NfseIssuer::MODEL) {
            return response($nfse->danfse($document), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "inline; filename=\"danfse-{$document->number}.pdf\""]);
        }

        return response($renderer->render($document), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.($document->model === 65 ? 'danfce' : 'danfe')."-{$document->number}.pdf\"",
        ]);
    }

    /** @return array<string, mixed> */
    public static function present(FiscalDocument $d): array
    {
        return $d->only(['id', 'model', 'series', 'number', 'access_key', 'environment', 'emission_type', 'status', 'source_type', 'source_id',
            'recipient_name', 'recipient_document', 'total_cents', 'protocol', 'status_code', 'status_message', 'attempts', 'last_error', 'previous_access_key'])
            + [
                'status_label' => FiscalDocument::STATUSES[$d->status] ?? $d->status,
                'branch' => ['id' => $d->branch_id, 'name' => $d->branch?->name],
                'issued_at' => $d->issued_at?->toIso8601String(), 'authorized_at' => $d->authorized_at?->toIso8601String(), 'canceled_at' => $d->canceled_at?->toIso8601String(),
                'next_attempt_at' => $d->next_attempt_at?->toIso8601String(),
                'cancel_until' => $d->status === 'authorized' && $d->authorized_at && $d->model !== NfseIssuer::MODEL ? $d->authorized_at->copy()->addMinutes((DocumentEvents::CANCEL_MINUTES[$d->model] ?? 0))->toIso8601String() : null,
            ];
    }
}
