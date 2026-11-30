<?php

namespace App\Modules\Pos\Services;

use App\Modules\Finance\Models\CashSession;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Services\FinanceDefaults;
use App\Modules\Finance\Services\SettlementService;
use App\Modules\Finance\Services\TitleService;
use App\Modules\Fiscal\Models\FiscalDocument;
use App\Modules\Fiscal\Services\DocumentIssuer;
use App\Modules\Inventory\Services\Quantity;
use App\Modules\MasterData\Models\PaymentMethod;
use App\Modules\MasterData\Models\Person;
use App\Modules\MasterData\Models\Product;
use App\Modules\MasterData\Services\PriceResolver;
use App\Modules\Payments\Models\PaymentCharge;
use App\Modules\Payments\Services\ChargeService;
use App\Modules\Pos\Models\PosPayment;
use App\Modules\Pos\Support\ScaleBarcode;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Tenant;
use App\Modules\Trade\Models\SalesOrder;
use App\Modules\Trade\Services\SalesService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Venda no PDV: um pedido de venda (canal "pos") criado, confirmado e faturado numa transação, com os pagamentos.
 *
 * - Itens: produto, quantidade (fracionada para KG) e preço da tabela padrão (ou o da etiqueta de balança).
 * - Pagamentos: várias formas; a soma cobre o total; troco só sai do dinheiro.
 * - Financeiro (se contratado): exige caixa aberto. Dinheiro entra no caixa na hora (título baixado);
 *   Pix e cartão ficam como título a receber do dia, para conciliar com o banco/adquirente. Pix com QR e cartão na
 *   maquininha Point (10B) chegam já pagos (charge_id): o título sai baixado na conta do Mercado Pago.
 * - Documento: com o módulo fiscal, a NFC-e é gerada logo após a venda; se falhar, a venda continua válida
 *   e a nota pode ser emitida depois pelo pedido.
 */
class PosService
{
    public function __construct(
        private SalesService $sales,
        private PriceResolver $prices,
        private TitleService $titles,
        private SettlementService $settlements,
        private DocumentIssuer $issuer,
        private ChargeService $charges,
    ) {}

    /**
     * Resolve o que foi lido/digitado: etiqueta de balança, código de barras, código do produto ou busca por nome.
     *
     * @return list<array<string, mixed>>
     */
    public function lookup(Tenant $tenant, string $term): array
    {
        $term = trim($term);
        $scale = ScaleBarcode::parse($term, $tenant->pos_scale_prefix, $tenant->pos_scale_code_digits, $tenant->pos_scale_mode);
        if ($scale !== null) {
            $product = $this->active()->where('code', $scale['code'])->first();
            if ($product !== null) {
                $line = $this->line($product);
                if ($scale['weight_grams'] !== null) {
                    $line['quantity'] = bcdiv((string) $scale['weight_grams'], '1000', 3);
                } elseif ($line['unit_price_cents'] > 0) {
                    // Etiqueta com preço: peso = preço ÷ preço por kg (3 casas, para cima); o desconto acerta o centavo.
                    $raw = bcdiv((string) $scale['price_cents'], (string) $line['unit_price_cents'], 6);
                    $quantity = bcdiv($raw, '1', 3);
                    $line['quantity'] = bccomp($quantity, $raw, 6) < 0 ? bcadd($quantity, '0.001', 3) : $quantity;
                    $line['discount_cents'] = max(0, Quantity::times($line['quantity'], $line['unit_price_cents']) - $scale['price_cents']);
                    $line['label_price_cents'] = $scale['price_cents'];
                }
                $line['from_scale'] = true;

                return [$line];
            }
        }

        $exact = $this->active()->where(fn ($q) => $q->where('barcode', $term)->orWhereRaw('lower(code) = ?', [mb_strtolower($term)]))->limit(5)->get();
        if ($exact->isNotEmpty()) {
            return $exact->map($this->line(...))->all();
        }

        return $this->active()->where('name', 'ilike', '%'.$term.'%')->orderBy('name')->limit(20)->get()->map($this->line(...))->all();
    }

    /** Atalhos: os mais vendidos no PDV nos últimos 30 dias (ou os primeiros em ordem alfabética). @return list<array<string, mixed>> */
    public function quickProducts(string $tenantId): array
    {
        $top = DB::table('sales_order_items as i')->join('sales_orders as o', 'o.id', '=', 'i.sales_order_id')
            ->where('o.tenant_id', $tenantId)->where('o.channel', 'pos')->where('o.status', 'invoiced')->where('o.invoiced_at', '>=', now()->subDays(30))
            ->groupBy('i.product_id')->orderByRaw('count(*) desc')->limit(24)->pluck('i.product_id');
        $products = $top->isNotEmpty()
            ? $this->active()->whereIn('id', $top)->get()->sortBy(fn ($p) => $top->search($p->id))->values()
            : $this->active()->orderBy('name')->limit(24)->get();

        return $products->map($this->line(...))->all();
    }

    /**
     * client_ref: código gerado no aparelho (SEUPDV off-line) para a venda não duplicar ao ser reenviada.
     *
     * @param  array{branch_id: string, cash_session_id?: ?string, customer_id?: ?string, customer_document?: ?string, client_ref?: ?string, offline_sold_at?: ?string, customer_name?: ?string, discount_cents?: ?int,
     *               document?: ?string, items: list<array{product_id: string, quantity: string, unit_price_cents?: ?int, discount_cents?: ?int}>,
     *               payments: list<array{payment_method_id: string, amount_cents: int}>}  $data
     * @return array{order: SalesOrder, change_cents: int, document: ?FiscalDocument, document_error: ?string}
     */
    public function sell(Tenant $tenant, array $data): array
    {
        // Mesmo client_ref (venda do SEUPDV reenviada) = a mesma venda: nunca duplica.
        if (! empty($data['client_ref'])) {
            $existing = SalesOrder::query()->where('client_ref', $data['client_ref'])->first();
            if ($existing !== null) {
                return ['order' => $existing->load(['items', 'customer']), 'change_cents' => (int) PosPayment::query()->where('sales_order_id', $existing->id)->sum('change_cents'),
                    'document' => null, 'document_error' => null, 'duplicate' => true];
            }
        }
        $branch = Branch::query()->findOrFail($data['branch_id']);
        $financeOn = in_array('financeiro', $tenant->modules ?? [], true);
        $fiscalOn = in_array('fiscal', $tenant->modules ?? [], true);
        $session = null;
        if ($financeOn) {
            $session = isset($data['cash_session_id']) ? CashSession::query()->where('status', 'open')->find($data['cash_session_id']) : null;
            if ($session === null) {
                throw ValidationException::withMessages(['cash_session_id' => 'Abra o caixa antes de vender.']);
            }
        }

        $change = 0;
        $order = DB::transaction(function () use ($tenant, $branch, $data, $session, &$change) {
            // customer_id: cliente já cadastrado (ex.: o do agendamento); senão, pelo documento ou consumidor final.
            $customer = isset($data['customer_id']) ? Person::query()->find($data['customer_id']) : null;
            $customer ??= $this->customer($tenant, $branch, $data['customer_document'] ?? null, $data['customer_name'] ?? null);
            $order = $this->sales->saveDraft(null, [
                'tenant_id' => $tenant->id, 'type' => 'order', 'channel' => 'pos', 'branch_id' => $branch->id, 'customer_id' => $customer->id,
                'discount_cents' => (int) ($data['discount_cents'] ?? 0), 'items' => $data['items'],
            ]);
            $this->sales->confirm($order->fresh());
            $order = $this->sales->invoice($order->fresh());
            // Taxa de serviço (gorjeta) e taxa de entrega (Food): cobradas junto nos pagamentos, fora da nota fiscal.
            $fee = max(0, (int) ($data['service_fee_cents'] ?? 0));
            $delivery = max(0, (int) ($data['delivery_fee_cents'] ?? 0));
            if ($fee + $delivery > 0) {
                $order->forceFill(['service_fee_cents' => $fee, 'delivery_fee_cents' => $delivery])->save();
            }
            $change = $this->payments($order, $data['payments'], $session, $fee + $delivery);
            if (! empty($data['client_ref'])) {
                $order->forceFill(['client_ref' => $data['client_ref'], 'offline_sold_at' => $data['offline_sold_at'] ?? null])->save();
            }

            return $order;
        });

        [$document, $documentError] = [null, null];
        if ($fiscalOn && ($data['document'] ?? 'nfce') !== 'none') {
            try {
                $document = $this->issuer->fromSalesOrder($order->fresh(['customer', 'branch']), ($data['document'] ?? 'nfce') === 'nfe' ? 55 : 65);
            } catch (ValidationException $e) {
                $documentError = collect($e->errors())->flatten()->implode(' ');
            }
        }

        return ['order' => $order->fresh(['items', 'customer']), 'change_cents' => $change, 'document' => $document, 'document_error' => $documentError];
    }

    /**
     * Pagamento com charge_id = Pix/cartão online (10B) já pago: a cobrança precisa ser desta empresa, do PDV, paga,
     * ainda não usada, do mesmo valor e de forma compatível (Pix → Pix; maquininha → cartão).
     *
     * @param  list<array{payment_method_id: string, amount_cents: int, charge_id?: ?string}>  $payments
     */
    private function payments(SalesOrder $order, array $payments, ?CashSession $session, int $fee = 0): int
    {
        $methods = PaymentMethod::query()->where('active', true)->whereIn('id', array_column($payments, 'payment_method_id'))->get()->keyBy('id');
        $chargeIds = array_values(array_filter(array_column($payments, 'charge_id')));
        $charges = PaymentCharge::query()->where('tenant_id', $order->tenant_id)->whereIn('id', $chargeIds)->lockForUpdate()->get()->keyBy('id');
        $paid = 0;
        $cash = 0;
        foreach ($payments as $i => $p) {
            if (! $methods->has($p['payment_method_id'])) {
                throw ValidationException::withMessages(["payments.{$i}.payment_method_id" => 'Forma de pagamento inválida ou inativa.']);
            }
            if (! empty($p['charge_id'])) {
                $charge = $charges->get($p['charge_id']);
                $type = $methods[$p['payment_method_id']]->type;
                $compatible = $charge !== null && ($charge->method === 'pix' ? $type === 'pix' : in_array($type, ['credit_card', 'debit_card'], true));
                if ($charge === null || $charge->payable_type !== 'pos' || $charge->status !== 'paid') {
                    throw ValidationException::withMessages(["payments.{$i}.charge_id" => 'Este pagamento online não está confirmado ou já foi usado em outra venda.']);
                }
                if ($charge->amount_cents !== $p['amount_cents'] || ! $compatible) {
                    throw ValidationException::withMessages(["payments.{$i}.charge_id" => 'O pagamento online não confere com a forma ou o valor lançado.']);
                }
            }
            $paid += $p['amount_cents'];
            $cash += $methods[$p['payment_method_id']]->type === 'cash' ? $p['amount_cents'] : 0;
        }
        $total = $order->total_cents + $fee;
        if ($paid < $total) {
            throw ValidationException::withMessages(['payments' => 'Faltam '.self::money($total - $paid).' para completar o pagamento de '.self::money($total).'.']);
        }
        $change = $paid - $total;
        if ($change > $cash) {
            throw ValidationException::withMessages(['payments' => 'Troco só em dinheiro: o valor em cartão/Pix passa do total da venda.']);
        }

        $account = $session ? FinancialAccount::query()->find($session->account_id) : null;
        $remainingChange = $change;
        foreach ($payments as $p) {
            $method = $methods[$p['payment_method_id']];
            $changeHere = $method->type === 'cash' ? min($remainingChange, $p['amount_cents']) : 0;
            $remainingChange -= $changeHere;
            $net = $p['amount_cents'] - $changeHere;
            $title = null;
            if ($session !== null && $net > 0) {
                $title = $this->titles->create([
                    'tenant_id' => $order->tenant_id, 'branch_id' => $order->branch_id, 'kind' => 'receivable', 'person_id' => $order->customer_id,
                    'category_id' => FinanceDefaults::categoryId($order->tenant_id, 'sales'), 'description' => "PDV venda {$order->number} — {$method->name}",
                    'document_type' => 'sales_order', 'document_id' => $order->id, 'due_date' => now()->toDateString(), 'amount_cents' => $net,
                ]);
                if ($method->type === 'cash') {
                    $this->settlements->settle($title, ['account_id' => $account->id, 'paid_at' => now()->toDateString(), 'principal_cents' => $net,
                        'interest_cents' => 0, 'fine_cents' => 0, 'discount_cents' => 0, 'payment_method_id' => $method->id]);
                }
            }
            // Pix/cartão online já pago: baixa o título na conta do Mercado Pago (sem esperar conciliação).
            $charge = ! empty($p['charge_id']) ? $charges[$p['charge_id']] : null;
            if ($charge !== null) {
                $this->charges->consumeForPos($charge, $title, $order->id);
            }
            PosPayment::create([
                'tenant_id' => $order->tenant_id, 'sales_order_id' => $order->id, 'payment_method_id' => $method->id, 'method_type' => $method->type,
                'amount_cents' => $p['amount_cents'], 'change_cents' => $changeHere, 'cash_session_id' => $session?->id, 'title_id' => $title?->id,
                'charge_id' => $charge?->id,
            ]);
        }

        return $change;
    }

    /** CPF/CNPJ informado → cliente existente ou novo; sem documento → "Consumidor final" da filial (UF da loja). */
    private function customer(Tenant $tenant, Branch $branch, ?string $document, ?string $name): Person
    {
        $document = $document !== null ? preg_replace('/\D/', '', $document) : '';
        if ($document !== '') {
            $existing = Person::query()->where('document', $document)->first();
            if ($existing !== null) {
                return $existing;
            }

            return Person::create([
                'tenant_id' => $tenant->id, 'kind' => strlen($document) === 14 ? 'company' : 'individual', 'document' => $document,
                'name' => mb_substr(trim((string) $name) ?: 'Consumidor', 0, 200), 'roles' => ['customer'], 'state' => $branch->uf,
                'ie_indicator' => 9, 'final_consumer' => true, 'active' => true,
            ]);
        }
        $default = $branch->pos_customer_id ? Person::query()->find($branch->pos_customer_id) : null;
        if ($default === null) {
            $default = Person::create([
                'tenant_id' => $tenant->id, 'kind' => 'individual', 'name' => 'CONSUMIDOR FINAL', 'roles' => ['customer'], 'state' => $branch->uf,
                'ie_indicator' => 9, 'final_consumer' => true, 'active' => true, 'notes' => "Consumidor não identificado do PDV — filial {$branch->name}.",
            ]);
            $branch->forceFill(['pos_customer_id' => $default->id])->save();
        }

        return $default;
    }

    /** @return Builder<Product> */
    private function active(): Builder
    {
        return Product::query()->with('unit')->where('active', true)->where('type', 'product');
    }

    /** @return array<string, mixed> */
    private function line(Product $product): array
    {
        return [
            'product_id' => $product->id, 'code' => $product->code, 'name' => $product->name, 'barcode' => $product->barcode,
            'unit' => $product->unit?->code, 'decimals' => (int) ($product->unit?->decimals ?? 0),
            'unit_price_cents' => $this->prices->priceFor($product)['price_cents'], 'quantity' => '1', 'discount_cents' => 0,
        ];
    }

    private static function money(int $cents): string
    {
        return 'R$ '.number_format($cents / 100, 2, ',', '.');
    }
}
