<?php

namespace App\Modules\Fiscal\Services;

use App\Modules\Finance\Services\FinanceDefaults;
use App\Modules\Finance\Services\TitleService;
use App\Modules\Fiscal\Models\InboundDocument;
use App\Modules\Fiscal\Models\InboundDocumentItem;
use App\Modules\Fiscal\Support\InboundCredits;
use App\Modules\Fiscal\Support\NFeXmlParser;
use App\Modules\Inventory\Services\Quantity;
use App\Modules\MasterData\Models\Person;
use App\Modules\MasterData\Models\Product;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Tenant;
use App\Modules\Trade\Models\PurchaseOrder;
use App\Modules\Trade\Services\PurchaseService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Notas de entrada (Fase 9.5): importa o XML da NF-e do fornecedor, vincula itens aos produtos, confere com o pedido
 * de compra (ou gera a compra) e dá entrada no estoque com o custo líquido dos créditos, gerando as contas a pagar
 * pelas duplicatas da nota. Os créditos (ICMS, IPI, PIS/COFINS, CBS/IBS, CIAP) ficam por item para as apurações (9.6).
 */
class InboundService
{
    /** Diferença de preço unitário (nota × pedido) acima da qual a conferência aponta divergência. */
    private const PRICE_TOLERANCE = '0.01';

    public function __construct(
        private PurchaseService $purchases,
        private TitleService $titles,
        private FiscalProfileService $profiles,
    ) {}

    /** Importa um XML. Recusa nota que não é para a empresa, duplicada ou sem itens. */
    public function import(Tenant $tenant, string $xml): InboundDocument
    {
        try {
            $nfe = NFeXmlParser::parse($xml);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }
        if ($nfe['model'] !== 55) {
            throw ValidationException::withMessages(['file' => 'Só NF-e (modelo 55) dá entrada por aqui.']);
        }
        $branch = $this->recipientBranch($tenant, (string) $nfe['recipient_document']);
        if (InboundDocument::query()->where('access_key', $nfe['access_key'])->exists()) {
            throw ValidationException::withMessages(['file' => "A nota {$nfe['number']} (chave {$nfe['access_key']}) já foi importada."]);
        }

        return DB::transaction(function () use ($tenant, $branch, $nfe, $xml) {
            $supplier = $this->supplier($tenant, $nfe['emitter']);
            $document = InboundDocument::create([
                'tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'access_key' => $nfe['access_key'], 'model' => $nfe['model'],
                'series' => $nfe['series'], 'number' => $nfe['number'], 'issued_at' => Carbon::parse($nfe['issued_at']), 'operation_name' => $nfe['operation_name'],
                'supplier_id' => $supplier->id, 'supplier_document' => $nfe['emitter']['document'], 'supplier_name' => mb_substr((string) $nfe['emitter']['name'], 0, 200),
                'supplier_uf' => $nfe['emitter']['state'], 'supplier_crt' => $nfe['emitter']['crt'] ?: null,
                'products_cents' => $nfe['totals']['products'], 'total_cents' => $nfe['totals']['total'], 'totals' => $nfe['totals'],
                'installments' => $nfe['installments'], 'protocol' => $nfe['protocol'], 'authorized' => $nfe['authorized'],
                'status' => 'pending', 'xml' => $xml, 'user_id' => Auth::id(),
            ]);
            foreach ($nfe['items'] as $item) {
                [$productId, $factor] = $this->suggestProduct($supplier->id, $item);
                $document->items()->create($item + ['tenant_id' => $tenant->id, 'product_id' => $productId, 'conversion_factor' => $factor]);
            }
            // Um único pedido de compra em aberto do fornecedor nesta filial: vincula para conferir.
            $open = PurchaseOrder::query()->where('supplier_id', $supplier->id)->where('branch_id', $branch->id)->whereIn('status', ['draft', 'sent'])->pluck('id');
            if ($open->count() === 1) {
                $document->purchase_order_id = $open->first();
            }
            $this->refresh($document);

            return $document;
        });
    }

    /**
     * Vínculos dos itens (produto + fator de conversão) e o pedido de compra a conferir.
     *
     * @param  list<array{item_id: string, product_id: ?string, conversion_factor?: ?string}>  $items
     */
    public function update(InboundDocument $document, array $items, ?string $purchaseOrderId): InboundDocument
    {
        $this->ensurePending($document);

        return DB::transaction(function () use ($document, $items, $purchaseOrderId) {
            foreach ($items as $i => $row) {
                $item = $document->items()->find($row['item_id']) ?? throw ValidationException::withMessages(["items.{$i}.item_id" => 'Item não pertence a esta nota.']);
                $item->forceFill(['product_id' => $row['product_id'], 'conversion_factor' => $row['conversion_factor'] ?? $item->conversion_factor ?? '1'])->save();
            }
            if ($purchaseOrderId !== null) {
                $order = PurchaseOrder::query()->whereIn('status', ['draft', 'sent'])->where('supplier_id', $document->supplier_id)->find($purchaseOrderId);
                if ($order === null) {
                    throw ValidationException::withMessages(['purchase_order_id' => 'Escolha um pedido de compra em aberto deste fornecedor.']);
                }
            }
            $document->forceFill(['purchase_order_id' => $purchaseOrderId])->save();
            $this->refresh($document);

            return $document->fresh(['items.product.unit']);
        });
    }

    /** Dá entrada: estoque (custo líquido), compra recebida, contas a pagar pelas duplicatas e memória dos vínculos. */
    public function receive(InboundDocument $document, bool $acceptDivergences): InboundDocument
    {
        $this->ensurePending($document);
        AssessmentService::ensureOpen($document->tenant_id, $document->issued_at); // créditos pertencem ao mês da nota
        $document->load('items.product.unit');
        $unmapped = $document->items->whereNull('product_id')->pluck('position');
        if ($unmapped->isNotEmpty()) {
            throw ValidationException::withMessages(['items' => 'Vincule os itens '.$unmapped->implode(', ').' a produtos antes de dar entrada.']);
        }
        $this->refresh($document);
        if ($document->items->contains(fn ($i) => $i->cost_cents === null)) {
            throw ValidationException::withMessages(['regime' => 'Defina o regime tributário da empresa na data da nota para calcular os créditos.']);
        }
        if (! empty($document->divergences) && ! $acceptDivergences) {
            throw ValidationException::withMessages(['divergences' => ['A nota diverge do pedido de compra: confira e confirme para dar entrada mesmo assim.', ...$document->divergences]]);
        }

        return DB::transaction(function () use ($document) {
            $lines = $document->items->map(function (InboundDocumentItem $item) {
                $quantity = $this->stockQuantity($item);

                return ['product_id' => $item->product_id, 'quantity' => $quantity, 'unit_cost_cents' => (int) round($item->cost_cents / max((float) $quantity, 0.001))];
            })->all();
            $order = $document->purchase_order_id ? PurchaseOrder::query()->find($document->purchase_order_id) : null;
            $order = $this->purchases->saveDraft($order, [
                'tenant_id' => $document->tenant_id, 'branch_id' => $document->branch_id, 'supplier_id' => $document->supplier_id,
                'issue_date' => $document->issued_at->toDateString(), 'source' => 'xml', 'invoice_key' => $document->access_key,
                'payable_cents' => $document->total_cents, 'notes' => "NF-e {$document->number} série {$document->series} — {$document->supplier_name}", 'items' => $lines,
            ]);
            $order = $this->purchases->receive($order->fresh());
            $this->payables($document, $order);
            foreach ($document->items as $item) {
                $this->remember($document, $item);
            }
            $document->forceFill(['status' => 'received', 'received_at' => now(), 'purchase_order_id' => $order->id])->save();

            return $document->fresh(['items.product.unit']);
        });
    }

    /** Memória "código do fornecedor → produto e fator", usada na próxima nota do mesmo fornecedor. */
    private function remember(InboundDocument $document, InboundDocumentItem $item): void
    {
        $key = ['tenant_id' => $document->tenant_id, 'supplier_id' => $document->supplier_id, 'supplier_code' => $item->supplier_code];
        $values = ['product_id' => $item->product_id, 'conversion_factor' => $item->conversion_factor, 'updated_at' => now()];
        if (DB::table('supplier_products')->where($key)->update($values) === 0) {
            DB::table('supplier_products')->insert($key + $values + ['id' => (string) Str::uuid(), 'created_at' => now()]);
        }
    }

    public function discard(InboundDocument $document): InboundDocument
    {
        $this->ensurePending($document);
        $document->forceFill(['status' => 'discarded'])->save();

        return $document;
    }

    /** Recalcula créditos/custo de cada item vinculado e as divergências com o pedido. */
    private function refresh(InboundDocument $document): void
    {
        $document->load('items.product.unit');
        $regime = $this->profiles->current($document->tenant_id, $document->issued_at)?->regime;
        foreach ($document->items as $item) {
            if ($item->product === null || $regime === null) {
                $item->forceFill(['credits' => null, 'cost_cents' => null])->save();

                continue;
            }
            $result = InboundCredits::compute($item->only(['gross_cents', 'discount_cents', 'freight_cents', 'insurance_cents', 'other_cents', 'taxes']), $regime, $item->product->sped_item_type);
            $item->forceFill(['credits' => $result['credits'], 'cost_cents' => $result['cost_cents']])->save();
        }
        $document->forceFill(['divergences' => $this->divergences($document)])->save();
    }

    /** @return list<string> */
    private function divergences(InboundDocument $document): array
    {
        if ($document->purchase_order_id === null) {
            return [];
        }
        $order = PurchaseOrder::query()->with('items.product')->find($document->purchase_order_id);
        if ($order === null) {
            return [];
        }
        $ordered = $order->items->groupBy('product_id');
        $messages = [];
        $received = $document->items->whereNotNull('product_id')->groupBy('product_id');
        foreach ($received as $productId => $items) {
            $name = $items->first()->product?->name ?? $items->first()->description;
            $quantity = $items->reduce(fn ($c, $i) => bcadd($c, $this->stockQuantity($i), 3), '0');
            $lines = $ordered->get($productId);
            if ($lines === null) {
                $messages[] = "{$name}: está na nota, mas não no pedido {$order->number}.";

                continue;
            }
            $expected = $lines->reduce(fn ($c, $l) => bcadd($c, (string) $l->quantity, 3), '0');
            if (bccomp($quantity, $expected, 3) !== 0) {
                $messages[] = "{$name}: pedido {$expected}, nota {$quantity}.";
            }
            $notePrice = bcdiv((string) $items->sum(fn ($i) => $i->gross_cents - $i->discount_cents), $quantity, 4);
            $orderPrice = (string) $lines->first()->unit_cost_cents;
            if (bccomp($orderPrice, '0', 4) > 0 && bccomp(bcdiv(bcsub($notePrice, $orderPrice, 4), $orderPrice, 6), self::PRICE_TOLERANCE, 6) > 0) {
                $messages[] = "{$name}: preço no pedido ".self::money((int) $orderPrice).', na nota '.self::money((int) round((float) $notePrice)).'.';
            }
        }
        foreach ($ordered as $productId => $lines) {
            if (! $received->has($productId)) {
                $messages[] = ($lines->first()->product?->name ?? $lines->first()->description).": está no pedido {$order->number}, mas não veio na nota.";
            }
        }

        return $messages;
    }

    /** Contas a pagar pelas duplicatas da nota (o que faltar para o vNF vence na emissão). */
    private function payables(InboundDocument $document, PurchaseOrder $order): void
    {
        $tenant = Tenant::withoutGlobalScopes()->find($document->tenant_id);
        if (! in_array('financeiro', $tenant->modules ?? [], true)) {
            return;
        }
        $dups = collect($document->installments ?? [])->filter(fn ($d) => $d['amount_cents'] > 0)->values();
        $rest = $document->total_cents - $dups->sum('amount_cents');
        $count = $dups->count() + ($rest > 0 ? 1 : 0);
        $base = ['tenant_id' => $document->tenant_id, 'branch_id' => $document->branch_id, 'kind' => 'payable', 'person_id' => $document->supplier_id,
            'category_id' => FinanceDefaults::categoryId($document->tenant_id, 'purchases'), 'document_type' => 'purchase_order', 'document_id' => $order->id,
            'issue_date' => $document->issued_at->toDateString(), 'installments' => $count];
        foreach ($dups as $i => $dup) {
            $this->titles->create($base + ['description' => "NF-e {$document->number} — {$document->supplier_name} (duplicata ".($dup['number'] ?? $i + 1).')',
                'installment' => $i + 1, 'due_date' => $dup['due_date'] ?? $document->issued_at->toDateString(), 'amount_cents' => $dup['amount_cents']]);
        }
        if ($rest > 0) {
            $this->titles->create($base + ['description' => "NF-e {$document->number} — {$document->supplier_name}", 'installment' => $count,
                'due_date' => $document->issued_at->toDateString(), 'amount_cents' => $rest]);
        }
    }

    /** Quantidade na unidade do nosso produto: quantidade da nota × fator, nas casas da unidade. */
    private function stockQuantity(InboundDocumentItem $item): string
    {
        $decimals = (int) ($item->product?->unit?->decimals ?? 3);
        $raw = bcmul((string) $item->quantity, (string) $item->conversion_factor, 6);

        return Quantity::of($decimals === 0 ? (string) round((float) $raw) : bcadd($raw, '0', $decimals), $decimals, 'quantity');
    }

    /** @return array{0: ?string, 1: string} produto sugerido e fator: memória do fornecedor, depois código de barras */
    private function suggestProduct(string $supplierId, array $item): array
    {
        $known = DB::table('supplier_products')->where('supplier_id', $supplierId)->where('supplier_code', $item['supplier_code'])->first();
        if ($known !== null && Product::query()->whereKey($known->product_id)->exists()) {
            return [$known->product_id, (string) $known->conversion_factor];
        }
        if ($item['gtin'] !== null) {
            $byGtin = Product::query()->where('barcode', $item['gtin'])->value('id');
            if ($byGtin !== null) {
                return [$byGtin, '1'];
            }
        }

        return [null, '1'];
    }

    /** Fornecedor pelo CNPJ/CPF do emitente; novo cadastro com os dados da nota se não existir. */
    private function supplier(Tenant $tenant, array $emitter): Person
    {
        $document = (string) $emitter['document'];
        $person = Person::query()->where('document', $document)->first();
        if ($person !== null) {
            if (! in_array('supplier', $person->roles ?? [], true)) {
                $person->forceFill(['roles' => [...($person->roles ?? []), 'supplier']])->save();
            }

            return $person;
        }

        return Person::create([
            'tenant_id' => $tenant->id, 'kind' => strlen($document) === 14 ? 'company' : 'individual', 'document' => $document,
            'name' => mb_substr((string) $emitter['name'], 0, 200), 'trade_name' => $emitter['trade_name'] ? mb_substr($emitter['trade_name'], 0, 200) : null,
            'state_registration' => $emitter['state_registration'], 'roles' => ['supplier'], 'street' => $emitter['street'], 'number' => $emitter['number'],
            'district' => $emitter['district'], 'city' => $emitter['city'], 'city_ibge' => $emitter['city_ibge'], 'state' => $emitter['state'],
            'zip' => $emitter['zip'], 'phone' => $emitter['phone'], 'ie_indicator' => $emitter['state_registration'] ? 1 : 9,
            'simples_optant' => in_array((int) $emitter['crt'], [1, 2, 4], true), 'active' => true,
        ]);
    }

    /** Destinatário da nota tem de ser uma filial da empresa (pelo CNPJ). */
    private function recipientBranch(Tenant $tenant, string $document): Branch
    {
        $branch = Branch::query()->where('cnpj', $document)->first();
        if ($branch === null && $document !== '' && preg_replace('/\D/', '', (string) $tenant->tax_id) === $document) {
            $branch = Branch::query()->orderByDesc('is_headquarters')->first();
        }
        if ($branch === null) {
            throw ValidationException::withMessages(['file' => "A nota é para o CNPJ/CPF {$document}, que não é de nenhuma filial desta empresa."]);
        }

        return $branch;
    }

    private function ensurePending(InboundDocument $document): void
    {
        if ($document->status !== 'pending') {
            throw ValidationException::withMessages(['status' => 'Esta nota já foi '.($document->status === 'received' ? 'recebida' : 'descartada').'.']);
        }
    }

    private static function money(int $cents): string
    {
        return 'R$ '.number_format($cents / 100, 2, ',', '.');
    }
}
