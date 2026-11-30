<?php

namespace App\Modules\Fiscal\Http\Controllers;

use App\Modules\Fiscal\Models\InboundDocument;
use App\Modules\Fiscal\Services\InboundService;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Support\TenantContext;
use App\Modules\Trade\Models\PurchaseOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use ZipArchive;

/** Notas de entrada: upload de XML (ou .zip com vários), conferência, vínculo dos itens e entrada no estoque. */
class InboundController
{
    private const MAX_FILES_IN_ZIP = 200;

    public function __construct(private InboundService $inbound, private TenantContext $context) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['nullable', Rule::in(array_keys(InboundDocument::STATUSES))], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $page = InboundDocument::query()->with('branch:id,name')->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('issued_at')->paginate($data['per_page'] ?? 25);

        return ApiResponse::paginated($page, $page->getCollection()->map(self::summary(...))->all());
    }

    /** Vários arquivos .xml e/ou .zip; cada nota é tratada à parte (uma ruim não impede as outras). */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:50'],
            'files.*' => ['file', 'max:10240', 'extensions:xml,zip'],
        ], ['files.*.extensions' => 'Envie arquivos .xml ou .zip.', 'files.*.max' => 'Cada arquivo tem no máximo 10 MB.']);
        $results = [];
        foreach ($request->file('files') as $file) {
            foreach ($this->xmls($file->getClientOriginalName(), $file->getRealPath()) as [$name, $content]) {
                try {
                    $document = $this->inbound->import($this->context->tenant(), $content);
                    $results[] = ['file' => $name, 'status' => 'imported', 'id' => $document->id, 'number' => $document->number, 'supplier' => $document->supplier_name];
                } catch (ValidationException $e) {
                    $results[] = ['file' => $name, 'status' => 'error', 'message' => collect($e->errors())->flatten()->first()];
                }
            }
        }

        return ApiResponse::success(['results' => $results, 'imported' => collect($results)->where('status', 'imported')->count()], 201);
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success($this->detail(InboundDocument::query()->findOrFail($id)));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $document = InboundDocument::query()->findOrFail($id);
        $tenantId = $this->context->tenantId();
        $data = $request->validate([
            'purchase_order_id' => ['nullable', 'uuid'],
            'items' => ['present', 'array'],
            'items.*.item_id' => ['required', 'uuid'],
            'items.*.product_id' => ['nullable', 'uuid', Rule::exists('products', 'id')->where('tenant_id', $tenantId)->where('type', 'product')->whereNull('deleted_at')],
            'items.*.conversion_factor' => ['nullable', 'numeric', 'gt:0', 'max:100000'],
        ]);

        return ApiResponse::success($this->detail($this->inbound->update($document, $data['items'], $data['purchase_order_id'] ?? null)));
    }

    public function receive(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['accept_divergences' => ['boolean']]);

        return ApiResponse::success($this->detail($this->inbound->receive(InboundDocument::query()->findOrFail($id), (bool) ($data['accept_divergences'] ?? false))));
    }

    public function discard(string $id): JsonResponse
    {
        return ApiResponse::success($this->detail($this->inbound->discard(InboundDocument::query()->findOrFail($id))));
    }

    public function xml(string $id): Response
    {
        $document = InboundDocument::query()->findOrFail($id);

        return response($document->xml, 200, ['Content-Type' => 'application/xml; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"{$document->access_key}.xml\""]);
    }

    /** @return list<array{0: string, 1: string}> nome e conteúdo de cada XML (de um .xml ou de dentro de um .zip) */
    private function xmls(string $name, string $path): array
    {
        if (! str_ends_with(mb_strtolower($name), '.zip')) {
            return [[$name, (string) file_get_contents($path)]];
        }
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return [[$name, '']];
        }
        $out = [];
        for ($i = 0; $i < min($zip->numFiles, self::MAX_FILES_IN_ZIP); $i++) {
            $entry = (string) $zip->getNameIndex($i);
            $size = (int) ($zip->statIndex($i)['size'] ?? 0);
            // Só .xml, lido em memória (nada é extraído para o disco) e com limite de tamanho por nota.
            if (str_ends_with(mb_strtolower($entry), '.xml') && $size > 0 && $size <= 2 * 1024 * 1024) {
                $out[] = [basename($entry), (string) $zip->getFromIndex($i)];
            }
        }
        $zip->close();

        return $out;
    }

    /** @return array<string, mixed> */
    public static function summary(InboundDocument $d): array
    {
        return $d->only(['id', 'access_key', 'series', 'number', 'supplier_name', 'supplier_document', 'total_cents', 'status', 'authorized', 'purchase_order_id'])
            + ['status_label' => InboundDocument::STATUSES[$d->status], 'issued_at' => $d->issued_at?->toIso8601String(), 'branch' => ['id' => $d->branch_id, 'name' => $d->branch?->name],
                'divergences_count' => count($d->divergences ?? [])];
    }

    /** @return array<string, mixed> */
    private function detail(InboundDocument $d): array
    {
        $d->load(['items.product.unit', 'branch:id,name']);
        $openOrders = PurchaseOrder::query()->where('supplier_id', $d->supplier_id)->whereIn('status', ['draft', 'sent'])->orderByDesc('issue_date')
            ->get(['id', 'number', 'issue_date', 'total_cents'])->map(fn ($o) => ['id' => $o->id, 'number' => $o->number, 'issue_date' => $o->issue_date?->toDateString(), 'total_cents' => $o->total_cents])->all();

        return self::summary($d) + [
            'operation_name' => $d->operation_name, 'protocol' => $d->protocol, 'supplier_id' => $d->supplier_id, 'supplier_uf' => $d->supplier_uf, 'supplier_crt' => $d->supplier_crt,
            'products_cents' => $d->products_cents, 'totals' => $d->totals, 'installments' => $d->installments, 'divergences' => $d->divergences ?? [],
            'received_at' => $d->received_at?->toIso8601String(), 'open_purchase_orders' => $openOrders,
            'items' => $d->items->map(fn ($i) => $i->only(['id', 'position', 'supplier_code', 'description', 'gtin', 'ncm', 'cfop', 'unit', 'gross_cents', 'discount_cents', 'taxes', 'credits', 'cost_cents', 'product_id'])
                + ['quantity' => (string) $i->quantity, 'conversion_factor' => (string) $i->conversion_factor,
                    'product' => $i->product ? ['id' => $i->product->id, 'code' => $i->product->code, 'name' => $i->product->name, 'unit' => $i->product->unit?->code, 'sped_item_type' => $i->product->sped_item_type] : null])->all(),
        ];
    }
}
