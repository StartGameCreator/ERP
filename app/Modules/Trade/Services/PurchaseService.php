<?php

namespace App\Modules\Trade\Services;

use App\Modules\Finance\Services\TitleService;
use App\Modules\Inventory\Services\Quantity;
use App\Modules\Inventory\Services\StockService;
use App\Modules\MasterData\Models\Product;
use App\Modules\Trade\Models\PurchaseOrder;
use App\Modules\Trade\Models\ReturnDocument;
use App\Modules\Trade\Support\DocumentNumbers;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pedidos de compra: rascunho → enviado → recebido (entrada no estoque + custo médio) ou cancelado.
 * Devolução de compra: sai do estoque, até o que foi recebido e ainda não devolvido.
 */
class PurchaseService
{
    public function __construct(private StockService $stock, private TitleService $titles) {}

    /** @param  array<string,mixed>  $data  já validado */
    public function saveDraft(?PurchaseOrder $order, array $data): PurchaseOrder
    {
        if ($order !== null && ! in_array($order->status, ['draft', 'sent'], true)) {
            throw ValidationException::withMessages(['status' => 'Pedido recebido ou cancelado não pode ser alterado.']);
        }

        return DB::transaction(function () use ($order, $data) {
            $tenantId = $data['tenant_id'];
            $order ??= new PurchaseOrder([
                'tenant_id' => $tenantId, 'number' => DocumentNumbers::next($tenantId, 'purchase_order'), 'status' => 'draft', 'user_id' => Auth::id(),
            ]);
            $order->fill(array_intersect_key($data, array_flip(['branch_id', 'supplier_id', 'payment_term_id', 'issue_date', 'expected_date', 'notes', 'source', 'invoice_key', 'payable_cents'])));
            $order->issue_date ??= now()->toDateString();
            $order->save();

            $order->items()->delete();
            $total = 0;
            foreach (array_values($data['items']) as $i => $item) {
                $product = Product::query()->with('unit')->findOrFail($item['product_id']);
                $quantity = Quantity::of($item['quantity'], (int) $product->unit->decimals, "items.{$i}.quantity");
                if (! Quantity::isPositive($quantity)) {
                    throw ValidationException::withMessages(["items.{$i}.quantity" => 'A quantidade deve ser maior que zero.']);
                }
                $lineTotal = Quantity::times($quantity, (int) $item['unit_cost_cents']);
                $order->items()->create([
                    'tenant_id' => $tenantId, 'product_id' => $product->id, 'description' => $product->name, 'quantity' => $quantity,
                    'unit_cost_cents' => (int) $item['unit_cost_cents'], 'total_cents' => $lineTotal, 'position' => $i + 1,
                ]);
                $total += $lineTotal;
            }
            $order->forceFill(['total_cents' => $total])->save();

            return $order->load('items');
        });
    }

    public function send(PurchaseOrder $order): PurchaseOrder
    {
        $this->expect($order, ['draft'], 'Só rascunhos podem ser enviados ao fornecedor.');
        $order->forceFill(['status' => 'sent'])->save();

        return $order;
    }

    /** Recebe tudo: entrada no estoque da filial e custo médio ponderado da empresa. */
    public function receive(PurchaseOrder $order): PurchaseOrder
    {
        $this->expect($order, ['draft', 'sent'], 'Este pedido não pode mais ser recebido.');
        if ($order->items->isEmpty()) {
            throw ValidationException::withMessages(['items' => 'Inclua ao menos um item.']);
        }

        return DB::transaction(function () use ($order) {
            foreach ($order->items as $item) {
                $product = Product::query()->lockForUpdate()->findOrFail($item->product_id);
                if ($product->type === 'product') {
                    $product->forceFill(['cost_cents' => $this->averageCost($product, (string) $item->quantity, $item->unit_cost_cents)])->save();
                }
                $this->stock->move($product, $order->branch_id, 'in', 'purchase_receipt', (string) $item->quantity, $item->unit_cost_cents, $order, "Compra {$order->number}");
            }
            $order->forceFill(['status' => 'received', 'received_at' => now()])->save();
            if ($order->source !== 'xml') {
                $this->titles->fromPurchase($order); // contas a pagar; na entrada por XML, os títulos saem das duplicatas da nota
            }

            return $order;
        });
    }

    public function cancel(PurchaseOrder $order): PurchaseOrder
    {
        $this->expect($order, ['draft', 'sent'], 'Pedido recebido não pode ser cancelado: registre uma devolução.');
        $order->forceFill(['status' => 'canceled', 'canceled_at' => now()])->save();

        return $order;
    }

    /** @param  array<int, array{product_id: string, quantity: mixed}>  $items */
    public function returnItems(PurchaseOrder $order, array $items, string $reason): ReturnDocument
    {
        $this->expect($order, ['received'], 'Só pedidos recebidos aceitam devolução.');

        return DB::transaction(function () use ($order, $items, $reason) {
            $lines = $order->items->groupBy('product_id');
            $returned = ReturnedQuantities::forPurchase($order);
            $document = ReturnDocument::create([
                'tenant_id' => $order->tenant_id, 'branch_id' => $order->branch_id, 'kind' => 'purchase',
                'number' => DocumentNumbers::next($order->tenant_id, 'purchase_return'), 'purchase_order_id' => $order->id,
                'total_cents' => 0, 'reason' => $reason, 'user_id' => Auth::id(),
            ]);
            $total = 0;
            foreach (array_values($items) as $i => $item) {
                $bought = $lines->get($item['product_id']);
                if ($bought === null) {
                    throw ValidationException::withMessages(["items.{$i}.product_id" => 'Produto não está neste pedido.']);
                }
                $product = $bought->first()->product;
                $quantity = Quantity::of($item['quantity'], (int) $product->unit->decimals, "items.{$i}.quantity");
                $boughtQty = $bought->reduce(fn ($c, $l) => bcadd($c, (string) $l->quantity, 3), '0');
                $available = bcsub($boughtQty, $returned[$product->id] ?? '0', 3);
                if (! Quantity::isPositive($quantity) || bccomp($quantity, $available, 3) > 0) {
                    throw ValidationException::withMessages(["items.{$i}.quantity" => "Quantidade acima do que pode ser devolvido ({$available})."]);
                }
                $unit = $bought->first()->unit_cost_cents;
                $lineTotal = Quantity::times($quantity, $unit);
                $document->items()->create(['tenant_id' => $order->tenant_id, 'product_id' => $product->id, 'quantity' => $quantity, 'unit_amount_cents' => $unit, 'total_cents' => $lineTotal]);
                $this->stock->move($product, $order->branch_id, 'out', 'purchase_return', $quantity, $unit, $document, "Devolução {$document->number} da compra {$order->number}");
                $returned[$product->id] = bcadd($returned[$product->id] ?? '0', $quantity, 3);
                $total += $lineTotal;
            }
            $document->forceFill(['total_cents' => $total])->save();
            $this->titles->fromReturn($document);

            return $document->load('items');
        });
    }

    /** Custo médio ponderado: (saldo da empresa × custo atual + entrada × custo da entrada) ÷ total. */
    private function averageCost(Product $product, string $quantity, int $unitCost): int
    {
        $current = $this->stock->companyQuantity($product);
        if (bccomp($current, '0', 3) <= 0 || $product->cost_cents === null) {
            return $unitCost;
        }
        $value = (float) bcadd(bcmul($current, (string) $product->cost_cents, 3), bcmul($quantity, (string) $unitCost, 3), 3);

        return (int) round($value / (float) bcadd($current, $quantity, 3));
    }

    /** @param  array<int,string>  $statuses */
    private function expect(PurchaseOrder $order, array $statuses, string $message): void
    {
        if (! in_array($order->status, $statuses, true)) {
            throw ValidationException::withMessages(['status' => $message]);
        }
        $order->loadMissing('items.product.unit');
    }
}
