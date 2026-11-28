<?php

namespace App\Modules\Fiscal\Http\Controllers;

use App\Modules\Fiscal\Models\FiscalDocument;
use App\Modules\Fiscal\Services\DanfeRenderer;
use App\Modules\Fiscal\Services\DocumentIssuer;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Trade\Models\SalesOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** Notas fiscais eletrônicas: emitir a partir do pedido faturado, listar, baixar o XML e o DANFE. */
class FiscalDocumentController
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(FiscalDocument::STATUSES))],
            'model' => ['nullable', Rule::in([55, 65])],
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

    public function store(Request $request, DocumentIssuer $issuer): JsonResponse
    {
        $data = $request->validate([
            'sales_order_id' => ['required', 'uuid'],
            'model' => ['required', 'integer', Rule::in([55, 65])],
        ]);
        $order = SalesOrder::query()->with(['customer', 'branch'])->findOrFail($data['sales_order_id']);

        return ApiResponse::success(self::present($issuer->fromSalesOrder($order, (int) $data['model'])->load('branch:id,name')), 201);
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

    public function danfe(string $id, DanfeRenderer $renderer): Response
    {
        $document = FiscalDocument::query()->findOrFail($id);

        return response($renderer->render($document), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.($document->model === 65 ? 'danfce' : 'danfe')."-{$document->number}.pdf\"",
        ]);
    }

    /** @return array<string, mixed> */
    public static function present(FiscalDocument $d): array
    {
        return $d->only(['id', 'model', 'series', 'number', 'access_key', 'environment', 'emission_type', 'status', 'source_type', 'source_id',
            'recipient_name', 'recipient_document', 'total_cents', 'protocol', 'status_code', 'status_message'])
            + [
                'status_label' => FiscalDocument::STATUSES[$d->status] ?? $d->status,
                'branch' => ['id' => $d->branch_id, 'name' => $d->branch?->name],
                'issued_at' => $d->issued_at?->toIso8601String(), 'authorized_at' => $d->authorized_at?->toIso8601String(), 'canceled_at' => $d->canceled_at?->toIso8601String(),
            ];
    }
}
