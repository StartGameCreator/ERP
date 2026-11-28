<?php

namespace App\Modules\Trade\Services;

use App\Modules\Finance\Services\TitleService;
use App\Modules\Fiscal\Services\AssessmentService;
use App\Modules\Fiscal\Services\SalesTaxService;
use App\Modules\Inventory\Services\Quantity;
use App\Modules\Inventory\Services\StockService;
use App\Modules\MasterData\Models\PriceTable;
use App\Modules\MasterData\Models\Product;
use App\Modules\MasterData\Services\PriceResolver;
use App\Modules\Trade\Models\ReturnDocument;
use App\Modules\Trade\Models\SalesOrder;
use App\Modules\Trade\Support\DocumentNumbers;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Orçamentos e pedidos de venda.
 * Pedido: rascunho → confirmado (reserva estoque) → faturado (baixa estoque); cancelar libera a reserva.
 * Orçamento: rascunho → aprovado/recusado → convertido em pedido. Orçamento não mexe no estoque.
 */
class SalesService
{
    public function __construct(private StockService $stock, private PriceResolver $prices, private TitleService $titles, private SalesTaxService $taxes) {}

    /**
     * Cria ou altera um rascunho. Item sem preço recebe o da tabela escolhida (ou padrão).
     *
     * @param  array<string,mixed>  $data  já validado (referências da empresa)
     */
    public function saveDraft(?SalesOrder $order, array $data): SalesOrder
    {
        if ($order !== null && $order->status !== 'draft') {
            throw ValidationException::withMessages(['status' => 'Só rascunhos podem ser alterados.']);
        }

        return DB::transaction(function () use ($order, $data) {
            $tenantId = $data['tenant_id'];
            $order ??= new SalesOrder([
                'tenant_id' => $tenantId,
                'type' => $data['type'],
                'number' => DocumentNumbers::next($tenantId, $data['type'] === 'quote' ? 'sales_quote' : 'sales_order'),
                'status' => 'draft',
                'user_id' => Auth::id(),
            ]);
            $order->fill(array_intersect_key($data, array_flip(['branch_id', 'customer_id', 'price_table_id', 'payment_method_id', 'payment_term_id', 'issue_date', 'valid_until', 'notes', 'fiscal_operation_id', 'channel'])));
            $order->issue_date ??= now()->toDateString();
            $order->save();

            $table = $order->price_table_id ? PriceTable::query()->find($order->price_table_id) : null;
            $order->items()->delete();
            $subtotal = 0;
            foreach (array_values($data['items']) as $i => $item) {
                $product = Product::query()->with('unit')->findOrFail($item['product_id']);
                $quantity = Quantity::of($item['quantity'], (int) $product->unit->decimals, "items.{$i}.quantity");
                if (! Quantity::isPositive($quantity)) {
                    throw ValidationException::withMessages(["items.{$i}.quantity" => 'A quantidade deve ser maior que zero.']);
                }
                $unit = $item['unit_price_cents'] ?? $this->prices->priceFor($product, $table)['price_cents'];
                $gross = Quantity::times($quantity, $unit);
                $discount = min((int) ($item['discount_cents'] ?? 0), $gross);
                $order->items()->create([
                    'tenant_id' => $tenantId, 'product_id' => $product->id, 'description' => $product->name, 'quantity' => $quantity,
                    'unit_price_cents' => $unit, 'discount_cents' => $discount, 'total_cents' => $gross - $discount, 'position' => $i + 1,
                ]);
                $subtotal += $gross - $discount;
            }
            $discount = min((int) ($data['discount_cents'] ?? 0), $subtotal);
            $order->forceFill(['subtotal_cents' => $subtotal, 'discount_cents' => $discount, 'total_cents' => $subtotal - $discount])->save();
            $this->taxes->calculate($order->unsetRelation('items')); // tributos (módulo fiscal): soma ST/IPI ao total

            return $order->load('items');
        });
    }

    public function confirm(SalesOrder $order): SalesOrder
    {
        $this->expect($order, 'order', ['draft'], 'Só pedidos em rascunho podem ser confirmados.');
        if ($order->items()->doesntExist()) {
            throw ValidationException::withMessages(['items' => 'Inclua ao menos um item.']);
        }

        return DB::transaction(function () use ($order) {
            $this->taxes->calculate($order);
            $this->taxes->ensureComplete($order);
            foreach ($order->items as $item) {
                $this->stock->reserve($item->product, $order->branch_id, (string) $item->quantity);
            }
            $order->forceFill(['status' => 'confirmed', 'confirmed_at' => now()])->save();

            return $order;
        });
    }

    public function invoice(SalesOrder $order): SalesOrder
    {
        $this->expect($order, 'order', ['confirmed'], 'Confirme o pedido antes de faturar.');
        AssessmentService::ensureOpen($order->tenant_id, now()); // mês já apurado e fechado não recebe faturamento

        return DB::transaction(function () use ($order) {
            $this->taxes->freeze($order); // recalcula na data do faturamento e congela
            foreach ($order->items as $item) {
                $this->stock->release($item->product, $order->branch_id, (string) $item->quantity);
                $this->stock->move($item->product, $order->branch_id, 'out', 'sale_invoice', (string) $item->quantity, $item->product->cost_cents, $order, "Pedido {$order->number}");
            }
            $order->forceFill(['status' => 'invoiced', 'invoiced_at' => now()])->save();
            if ($order->channel !== 'pos') {
                $this->titles->fromSale($order); // contas a receber (módulo financeiro); no PDV os títulos saem dos pagamentos
            }

            return $order;
        });
    }

    public function cancel(SalesOrder $order): SalesOrder
    {
        if ($order->status === 'invoiced') {
            throw ValidationException::withMessages(['status' => 'Pedido faturado não pode ser cancelado: registre uma devolução.']);
        }
        if (in_array($order->status, ['canceled', 'converted'], true)) {
            throw ValidationException::withMessages(['status' => 'Este documento já foi encerrado.']);
        }

        return DB::transaction(function () use ($order) {
            if ($order->status === 'confirmed') {
                foreach ($order->items as $item) {
                    $this->stock->release($item->product, $order->branch_id, (string) $item->quantity);
                }
            }
            $order->forceFill(['status' => $order->isQuote() ? 'rejected' : 'canceled', 'canceled_at' => now()])->save();

            return $order;
        });
    }

    public function approveQuote(SalesOrder $quote): SalesOrder
    {
        $this->expect($quote, 'quote', ['draft'], 'Só orçamentos em rascunho podem ser aprovados.');
        $quote->forceFill(['status' => 'approved'])->save();

        return $quote;
    }

    /** Gera um pedido (rascunho) com os itens e preços do orçamento. */
    public function convertQuote(SalesOrder $quote): SalesOrder
    {
        $this->expect($quote, 'quote', ['draft', 'approved'], 'Este orçamento não pode mais virar pedido.');
        if ($quote->valid_until !== null && $quote->valid_until->endOfDay()->isPast()) {
            throw ValidationException::withMessages(['valid_until' => 'Orçamento vencido: atualize a validade antes de converter.']);
        }

        return DB::transaction(function () use ($quote) {
            $order = $this->saveDraft(null, [
                'tenant_id' => $quote->tenant_id, 'type' => 'order', 'branch_id' => $quote->branch_id, 'customer_id' => $quote->customer_id,
                'price_table_id' => $quote->price_table_id, 'payment_method_id' => $quote->payment_method_id, 'payment_term_id' => $quote->payment_term_id,
                'notes' => $quote->notes, 'discount_cents' => $quote->discount_cents,
                'items' => $quote->items->map(fn ($i) => [
                    'product_id' => $i->product_id, 'quantity' => (string) $i->quantity, 'unit_price_cents' => $i->unit_price_cents, 'discount_cents' => $i->discount_cents,
                ])->all(),
            ]);
            $order->forceFill(['quote_id' => $quote->id])->save();
            $quote->forceFill(['status' => 'converted'])->save();

            return $order;
        });
    }

    /**
     * Devolução de pedido faturado: volta ao estoque da filial, até o que foi faturado e ainda não devolvido.
     *
     * @param  array<int, array{product_id: string, quantity: mixed}>  $items
     */
    public function returnItems(SalesOrder $order, array $items, string $reason): ReturnDocument
    {
        $this->expect($order, 'order', ['invoiced'], 'Só pedidos faturados aceitam devolução.');
        AssessmentService::ensureOpen($order->tenant_id, now());

        return DB::transaction(function () use ($order, $items, $reason) {
            $lines = $order->items->groupBy('product_id');
            $returned = ReturnedQuantities::forSale($order);
            $document = ReturnDocument::create([
                'tenant_id' => $order->tenant_id, 'branch_id' => $order->branch_id, 'kind' => 'sale',
                'number' => DocumentNumbers::next($order->tenant_id, 'sale_return'), 'sales_order_id' => $order->id,
                'total_cents' => 0, 'reason' => $reason, 'user_id' => Auth::id(),
            ]);
            $total = 0;
            foreach (array_values($items) as $i => $item) {
                $sold = $lines->get($item['product_id']);
                if ($sold === null) {
                    throw ValidationException::withMessages(["items.{$i}.product_id" => 'Produto não está neste pedido.']);
                }
                $product = $sold->first()->product;
                $quantity = Quantity::of($item['quantity'], (int) $product->unit->decimals, "items.{$i}.quantity");
                $soldQty = $sold->reduce(fn ($c, $l) => bcadd($c, (string) $l->quantity, 3), '0');
                $available = bcsub($soldQty, $returned[$product->id] ?? '0', 3);
                if (! Quantity::isPositive($quantity) || bccomp($quantity, $available, 3) > 0) {
                    throw ValidationException::withMessages(["items.{$i}.quantity" => "Quantidade acima do que pode ser devolvido ({$available})."]);
                }
                // Valor unitário efetivamente cobrado: líquido do item, menos o rateio do desconto do pedido,
                // mais ST/FCP-ST/IPI somados ao total (o cliente recebe de volta o que pagou).
                $charged = $sold->sum('total_cents') - $sold->sum('order_discount_cents') + $sold->sum('taxes_added_cents');
                $unit = (int) round($charged / (float) $soldQty);
                $lineTotal = Quantity::times($quantity, $unit);
                $document->items()->create(['tenant_id' => $order->tenant_id, 'product_id' => $product->id, 'quantity' => $quantity, 'unit_amount_cents' => $unit, 'total_cents' => $lineTotal]);
                $this->stock->move($product, $order->branch_id, 'in', 'sale_return', $quantity, $product->cost_cents, $document, "Devolução {$document->number} do pedido {$order->number}");
                $returned[$product->id] = bcadd($returned[$product->id] ?? '0', $quantity, 3);
                $total += $lineTotal;
            }
            $document->forceFill(['total_cents' => $total])->save();
            $this->titles->fromReturn($document);

            return $document->load('items');
        });
    }

    /** @param  array<int,string>  $statuses */
    private function expect(SalesOrder $order, string $type, array $statuses, string $message): void
    {
        if ($order->type !== $type || ! in_array($order->status, $statuses, true)) {
            throw ValidationException::withMessages(['status' => $message]);
        }
        $order->loadMissing('items.product.unit');
    }
}
