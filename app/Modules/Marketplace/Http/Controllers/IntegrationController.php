<?php

namespace App\Modules\Marketplace\Http\Controllers;

use App\Modules\Fiscal\Http\Controllers\FiscalDocumentController;
use App\Modules\Fiscal\Models\FiscalDocument;
use App\Modules\Fiscal\Services\DocumentIssuer;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Services\Quantity;
use App\Modules\Inventory\Services\StockService;
use App\Modules\Marketplace\Models\MarketplaceLink;
use App\Modules\Marketplace\Services\OrderImporter;
use App\Modules\Marketplace\Services\Provisioner;
use App\Modules\MasterData\Models\Product;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Support\TenantContext;
use App\Modules\Trade\Models\SalesOrder;
use App\Modules\Trade\Services\SalesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * API de integração usada pelo marketplace (token técnico de uma empresa). Contrato estável e enxuto:
 * catálogo com saldo disponível, ajuste de estoque, pedidos (importar, consultar, cancelar) e nota fiscal.
 */
class IntegrationController
{
    public function __construct(private TenantContext $context) {}

    /** Situação da conexão (o marketplace usa para testar a ligação). */
    public function status(Request $request): JsonResponse
    {
        $tenant = $this->context->tenant();

        return ApiResponse::success([
            'tenant_id' => $tenant?->id,
            'company' => $tenant?->trade_name ?: $tenant?->legal_name,
            'modules' => $tenant?->modules ?? [],
            'branch_id' => $this->branch()->id,
        ]);
    }

    /** Catálogo: produtos físicos com preço e saldo disponível (físico − reservado) somado das filiais. */
    public function products(Request $request): JsonResponse
    {
        $data = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
            'updated_since' => ['nullable', 'date'],
        ]);

        $page = Product::query()
            ->where('type', 'product')
            ->when($data['updated_since'] ?? null, fn ($q, $since) => $q->where('updated_at', '>=', $since))
            ->orderBy('created_at')->orderBy('id')
            ->paginate($data['per_page'] ?? 100, ['*'], 'page', $data['page'] ?? 1);

        $ids = $page->getCollection()->pluck('id')->all();
        $available = StockBalance::query()->whereIn('product_id', $ids)
            ->selectRaw('product_id, sum(quantity - reserved) as available')
            ->groupBy('product_id')->pluck('available', 'product_id');

        return ApiResponse::paginated($page, $page->getCollection()->map(fn (Product $p) => [
            'id' => $p->id,
            'code' => $p->code,
            'name' => $p->name,
            'description' => $p->description,
            'barcode' => $p->barcode,
            'price_cents' => (int) $p->price_cents,
            'stock' => max(0, (int) floor((float) ($available[$p->id] ?? 0))),
            'active' => (bool) $p->active,
            'updated_at' => $p->updated_at?->toIso8601String(),
        ])->all());
    }

    /** Balanço vindo do marketplace: o saldo físico da loja virtual passa a ser a quantidade informada. */
    public function updateStock(Request $request, string $id, StockService $stock): JsonResponse
    {
        $data = $request->validate(['quantity' => ['required', 'integer', 'min:0', 'max:100000000']]);
        $product = Product::query()->where('type', 'product')->findOrFail($id);
        $stock->count($product, $this->branch()->id, Quantity::of((string) $data['quantity'], 3, 'quantity'), config('marketplace.name').': ajuste de estoque');

        return ApiResponse::success(['id' => $product->id, 'quantity' => $data['quantity']]);
    }

    public function storeOrder(Request $request, OrderImporter $importer): JsonResponse
    {
        $data = $request->validate([
            'external_id' => ['required', 'string', 'max:36'],
            'customer' => ['required', 'array'],
            'customer.name' => ['required', 'string', 'max:200'],
            'customer.email' => ['nullable', 'email', 'max:255'],
            'customer.document' => ['nullable', 'string', 'max:20'],
            'customer.phone' => ['nullable', 'string', 'max:30'],
            'customer.address' => ['nullable', 'array'],
            'customer.address.*' => ['nullable', 'string', 'max:150'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_id' => ['required', 'uuid'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price_cents' => ['required', 'integer', 'min:0'],
            'discount_cents' => ['nullable', 'integer', 'min:0'],
            'shipping_cents' => ['nullable', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        // Todos os produtos precisam ser desta empresa (o escopo da empresa já filtra; aqui a mensagem fica clara).
        $ids = array_unique(array_column($data['items'], 'product_id'));
        $missing = array_diff($ids, Product::query()->whereIn('id', $ids)->pluck('id')->all());
        if ($missing) {
            throw ValidationException::withMessages(['items' => 'Produto(s) não encontrado(s) no ERP: '.implode(', ', $missing).'. Sincronize o catálogo.']);
        }

        $result = $importer->import($this->link($request), $this->branch()->id, $data);

        return ApiResponse::success($this->order($result['order']) + ['warnings' => $result['warnings']], $result['created'] ? 201 : 200);
    }

    public function showOrder(string $id): JsonResponse
    {
        return ApiResponse::success($this->order($this->findOrder($id)));
    }

    /** Cancela (libera a reserva). Idempotente: pedido já cancelado responde normalmente. */
    public function cancelOrder(string $id, SalesService $sales): JsonResponse
    {
        $order = $this->findOrder($id);
        if ($order->status !== 'canceled') {
            $order = $sales->cancel($order);
        }

        return ApiResponse::success($this->order($order->fresh()));
    }

    /**
     * Fatura o pedido (baixa o estoque e gera o contas a receber) e emite a NF-e (modelo 55).
     * Reenvio devolve a nota já emitida. Exige o módulo fiscal e um emissor (certificado A1) configurado.
     */
    public function invoiceOrder(string $id, SalesService $sales, DocumentIssuer $issuer): JsonResponse
    {
        $order = $this->findOrder($id);
        if (! in_array('fiscal', $this->context->tenant()?->modules ?? [], true)) {
            throw ValidationException::withMessages(['fiscal' => 'A empresa não tem o módulo fiscal liberado.']);
        }

        $document = FiscalDocument::query()->where('source_type', 'sales_order')->where('source_id', $order->id)
            ->whereIn('model', [55, 65])->whereNotIn('status', ['rejected', 'denied'])->latest()->first();

        if ($document === null) {
            if ($order->status === 'draft') {
                $order = $sales->confirm($order);
            }
            if ($order->status === 'confirmed') {
                $order = $sales->invoice($order);
            }
            try {
                $document = $issuer->fromSalesOrder($order->fresh(['customer', 'branch']), 55);
            } catch (ValidationException $e) {
                throw $e;
            } catch (Throwable $e) {
                throw ValidationException::withMessages(['fiscal' => 'Não foi possível emitir a nota: '.OrderImporter::message($e)]);
            }
        }

        return ApiResponse::success($this->document($document));
    }

    /** Situação atual da nota do pedido (a transmissão à SEFAZ é assíncrona). */
    public function showInvoice(string $id): JsonResponse
    {
        $order = $this->findOrder($id);
        $document = FiscalDocument::query()->where('source_type', 'sales_order')->where('source_id', $order->id)
            ->whereIn('model', [55, 65])->latest()->firstOrFail();

        return ApiResponse::success($this->document($document));
    }

    /** @return array<string, mixed> */
    private function document(FiscalDocument $d): array
    {
        $files = fn (string $format) => in_array($d->status, ['authorized', 'contingency'], true)
            ? URL::temporarySignedRoute('marketplace.document', now()->addHour(), ['tenant' => $d->tenant_id, 'id' => $d->id, 'format' => $format], absolute: false)
            : null;

        return FiscalDocumentController::present($d) + ['pdf_path' => $files('pdf'), 'xml_path' => $files('xml')];
    }

    /** @return array<string, mixed> */
    private function order(SalesOrder $o): array
    {
        return [
            'id' => $o->id,
            'number' => $o->number,
            'status' => $o->status,
            'external_ref' => $o->client_ref,
            'total_cents' => $o->total_cents,
            'confirmed_at' => $o->confirmed_at?->toIso8601String(),
            'invoiced_at' => $o->invoiced_at?->toIso8601String(),
            'canceled_at' => $o->canceled_at?->toIso8601String(),
        ];
    }

    private function findOrder(string $id): SalesOrder
    {
        // Aceita o id do ERP (uuid) ou o id do pedido no marketplace.
        return SalesOrder::query()->where('channel', OrderImporter::CHANNEL)
            ->where(fn ($q) => preg_match('/^[0-9a-f-]{36}$/i', $id) ? $q->whereKey($id) : $q->where('client_ref', OrderImporter::ref($id)))
            ->firstOrFail();
    }

    private function link(Request $request): MarketplaceLink
    {
        return $request->attributes->get('marketplace_link');
    }

    private function branch(): Branch
    {
        return Branch::query()->where('code', Provisioner::BRANCH_CODE)->first()
            ?? Branch::query()->where('is_headquarters', true)->firstOrFail();
    }
}
