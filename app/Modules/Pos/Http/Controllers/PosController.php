<?php

namespace App\Modules\Pos\Http\Controllers;

use App\Modules\Finance\Models\CashSession;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Fiscal\Http\Controllers\FiscalDocumentController;
use App\Modules\Fiscal\Models\FiscalEmitter;
use App\Modules\Inventory\Services\InsufficientStock;
use App\Modules\MasterData\Models\PaymentMethod;
use App\Modules\MasterData\Models\Product;
use App\Modules\MasterData\Rules\BrazilianDocument;
use App\Modules\MasterData\Services\PriceResolver;
use App\Modules\Payments\Models\PaymentTerminal;
use App\Modules\Payments\Services\PaymentAccountService;
use App\Modules\Pos\Models\PosPayment;
use App\Modules\Pos\Services\PosService;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Support\TenantContext;
use App\Modules\Trade\Models\SalesOrder;
use App\Modules\Trade\Support\TradeRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** PDV (frente de caixa): dados para abrir a tela, busca/leitura de produtos e a venda. */
class PosController
{
    public function __construct(private PosService $pos, private TenantContext $context) {}

    /** Tudo que a tela precisa ao abrir: filiais, formas de pagamento, caixas abertos, atalhos e se emite NFC-e. */
    public function bootstrap(): JsonResponse
    {
        $tenant = $this->context->tenant();
        $modules = $tenant->modules ?? [];
        $branches = Branch::query()->where('status', 'active')->orderByDesc('is_headquarters')->orderBy('name')->get();
        $emitters = FiscalEmitter::query()->whereIn('branch_id', $branches->pluck('id'))->get()->keyBy('branch_id');
        $sessions = in_array('financeiro', $modules, true)
            ? CashSession::query()->where('status', 'open')->get()->map(fn (CashSession $s) => [
                'id' => $s->id, 'account_id' => $s->account_id, 'account' => FinancialAccount::query()->find($s->account_id)?->only(['name', 'branch_id']),
                'opened_at' => $s->opened_at?->toIso8601String(),
            ])->all()
            : [];

        return ApiResponse::success([
            // Cabeçalho do cupom (SEUPOS/SEUPDV).
            'company' => ['name' => $tenant->trade_name ?: $tenant->legal_name, 'legal_name' => $tenant->legal_name, 'document' => $tenant->tax_id],
            'branches' => $branches->map(fn (Branch $b) => [
                'id' => $b->id, 'name' => $b->name, 'uf' => $b->uf, 'cnpj' => $b->cnpj, 'address' => $b->address,
                // NFC-e pronta: módulo fiscal + certificado + CSC na filial.
                'nfce_ready' => in_array('fiscal', $modules, true) && ($e = $emitters->get($b->id)) !== null && $e->hasCertificate() && $e->csc_id !== null,
            ])->all(),
            'payment_methods' => PaymentMethod::query()->where('active', true)->orderBy('name')->get(['id', 'name', 'type'])->all(),
            'cash_sessions' => $sessions,
            'requires_cash_session' => in_array('financeiro', $modules, true),
            'fiscal' => in_array('fiscal', $modules, true),
            'quick_products' => $this->pos->quickProducts($tenant->id),
            'online_payments' => $this->onlinePayments($modules, $tenant->id),
        ]);
    }

    public function lookup(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['required', 'string', 'min:1', 'max:60']]);

        return ApiResponse::success($this->pos->lookup($this->context->tenant(), $data['q']));
    }

    public function sell(Request $request): JsonResponse
    {
        if ($request->filled('customer_document')) {
            $request->merge(['customer_document' => preg_replace('/\D/', '', (string) $request->input('customer_document'))]);
        }
        $data = $request->validate([
            'branch_id' => ['required', 'uuid', TradeRules::own('branches')],
            'cash_session_id' => ['nullable', 'uuid'],
            'customer_document' => ['nullable', 'string', new BrazilianDocument],
            'customer_name' => ['nullable', 'string', 'max:200'],
            'discount_cents' => ['nullable', 'integer', 'min:0'],
            'document' => ['nullable', Rule::in(['nfce', 'nfe', 'none'])],
            'payments' => ['required', 'array', 'min:1', 'max:10'],
            'payments.*.payment_method_id' => ['required', 'uuid'],
            'payments.*.amount_cents' => ['required', 'integer', 'min:1'],
            'payments.*.charge_id' => ['nullable', 'uuid', 'distinct'],
            'client_ref' => ['nullable', 'string', 'regex:/^[A-Za-z0-9-]{8,40}$/'],
        ] + TradeRules::items(false), ['payments.required' => 'Informe o pagamento.']);
        if (($data['document'] ?? 'nfce') === 'nfe' && strlen((string) ($data['customer_document'] ?? '')) !== 14) {
            return ApiResponse::error('VALIDATION_ERROR', 'Dados inválidos.', 422, ['customer_document' => ['NF-e no PDV é para cliente empresa: informe o CNPJ.']]);
        }
        $result = $this->pos->sell($this->context->tenant(), $data);

        return ApiResponse::success(self::receipt($result['order']) + [
            'change_cents' => $result['change_cents'],
            'document' => $result['document'] ? FiscalDocumentController::present($result['document']->load('branch:id,name')) : null,
            'document_error' => $result['document_error'],
        ], 201);
    }

    /**
     * Catálogo para o caixa off-line (SEUPDV): produtos ativos com preço, código de barras e unidade, para buscar sem
     * internet. O aparelho guarda e troca inteiro a cada atualização.
     */
    public function catalog(Request $request, PriceResolver $prices): JsonResponse
    {
        $request->validate(['branch_id' => ['nullable', 'uuid']]);
        $products = Product::query()->with('unit')->where('active', true)->where('type', 'product')->orderBy('name')->limit(20000)->get();

        return ApiResponse::success(['generated_at' => now()->toIso8601String(), 'products' => $products->map(fn (Product $p) => [
            'product_id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'barcode' => $p->barcode, 'unit' => $p->unit?->code, 'decimals' => (int) ($p->unit?->decimals ?? 0),
            'unit_price_cents' => $prices->priceFor($p)['price_cents'],
        ])->all()]);
    }

    /**
     * Sincroniza as vendas feitas off-line (SEUPDV). Cada uma é tratada sozinha: criada, já existente (reenvio) ou
     * recusada com o motivo (fica no aparelho para conferência). Sem nota na sincronização: a NFC-e é emitida depois pelo
     * pedido (contingência off-line real depende do certificado).
     */
    public function sync(Request $request): JsonResponse
    {
        $sales = $request->validate(['sales' => ['required', 'array', 'min:1', 'max:50']])['sales'];
        $results = [];
        foreach ($sales as $n => $sale) {
            $ref = is_array($sale) ? (string) ($sale['client_ref'] ?? '') : '';
            try {
                if (is_array($sale) && ! empty($sale['customer_document'])) {
                    $sale['customer_document'] = preg_replace('/\D/', '', (string) $sale['customer_document']);
                }
                $data = Validator::make(is_array($sale) ? $sale : [], [
                    'client_ref' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{8,40}$/'], 'sold_at' => ['required', 'date', 'before_or_equal:'.now()->addMinutes(10)->toIso8601String()],
                    'branch_id' => ['required', 'uuid', TradeRules::own('branches')], 'cash_session_id' => ['nullable', 'uuid'],
                    'customer_document' => ['nullable', 'string', new BrazilianDocument], 'customer_name' => ['nullable', 'string', 'max:200'],
                    'discount_cents' => ['nullable', 'integer', 'min:0'], 'payments' => ['required', 'array', 'min:1', 'max:10'],
                    'payments.*.payment_method_id' => ['required', 'uuid'], 'payments.*.amount_cents' => ['required', 'integer', 'min:1'],
                ] + TradeRules::items(false))->validate();
                $result = $this->pos->sell($this->context->tenant(), ['document' => 'none', 'offline_sold_at' => $data['sold_at']] + $data);
                $results[] = ['client_ref' => $ref, 'status' => ($result['duplicate'] ?? false) ? 'duplicate' : 'created', 'order_id' => $result['order']->id, 'number' => $result['order']->number];
            } catch (ValidationException $e) {
                $results[] = ['client_ref' => $ref, 'status' => 'rejected', 'error' => collect($e->errors())->flatten()->implode(' ')];
            } catch (InsufficientStock $e) {
                $results[] = ['client_ref' => $ref, 'status' => 'rejected', 'error' => $e->getMessage()];
            }
        }

        return ApiResponse::success(['results' => $results]);
    }

    /** Comprovante da venda (itens, pagamentos e troco). @return array<string, mixed> */
    public static function receipt(SalesOrder $order): array
    {
        $payments = PosPayment::query()->with('method:id,name')->where('sales_order_id', $order->id)->get();

        return [
            'id' => $order->id, 'number' => $order->number, 'invoiced_at' => $order->invoiced_at?->toIso8601String(),
            'customer' => ['name' => $order->customer?->name, 'document' => $order->customer?->document],
            'items' => $order->items->map(fn ($i) => ['description' => $i->description, 'quantity' => (string) $i->quantity, 'unit_price_cents' => $i->unit_price_cents, 'total_cents' => $i->total_cents])->all(),
            'subtotal_cents' => $order->subtotal_cents, 'discount_cents' => $order->discount_cents, 'taxes_added_cents' => $order->taxes_added_cents, 'total_cents' => $order->total_cents,
            'payments' => $payments->map(fn ($p) => ['method' => $p->method?->name, 'type' => $p->method_type, 'amount_cents' => $p->amount_cents, 'change_cents' => $p->change_cents])->all(),
        ];
    }

    /**
     * Pix com QR e maquininha Point (10B): disponíveis com o módulo de pagamentos e a conta Mercado Pago configurada.
     *
     * @param  list<string>  $modules
     * @return array{pix: bool, terminals: list<array{id: string, name: string, branch_id: string}>}
     */
    private function onlinePayments(array $modules, string $tenantId): array
    {
        $account = in_array('pagamentos', $modules, true) ? PaymentAccountService::of($tenantId, null) : null;
        if ($account === null || ! $account->active || ! $account->hasToken()) {
            return ['pix' => false, 'terminals' => []];
        }

        return [
            'pix' => in_array('pix', $account->methods ?? [], true),
            'terminals' => PaymentTerminal::query()->where('account_id', $account->id)->where('active', true)->orderBy('name')->get(['id', 'name', 'branch_id'])->toArray(),
        ];
    }
}
