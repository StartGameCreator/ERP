<?php

namespace App\Modules\Finance\Services;

use App\Modules\Finance\Models\Title;
use App\Modules\MasterData\Models\PaymentTerm;
use App\Modules\Tenants\Models\Tenant;
use App\Modules\Trade\Models\PurchaseOrder;
use App\Modules\Trade\Models\ReturnDocument;
use App\Modules\Trade\Models\SalesOrder;
use App\Modules\Trade\Support\DocumentNumbers;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Títulos a receber e a pagar. Vendas faturadas e compras recebidas geram títulos pelas parcelas
 * da condição de pagamento (se a empresa tem o módulo "financeiro"); devoluções abatem o que está
 * em aberto e, se já foi pago, geram um crédito a devolver.
 */
class TitleService
{
    /** @param  array<string,mixed>  $data  já validado */
    public function create(array $data): Title
    {
        return Title::create($data + [
            'number' => DocumentNumbers::next($data['tenant_id'], 'title_'.$data['kind']),
            'issue_date' => now()->toDateString(),
            'status' => 'open',
        ]);
    }

    /**
     * Gera as parcelas de um valor: dias da condição de pagamento (sem condição = à vista).
     * Centavos que sobram da divisão vão para a primeira parcela.
     *
     * @return Collection<int, Title>
     */
    public function installments(string $kind, string $tenantId, ?string $branchId, ?string $personId, int $totalCents, Carbon $issue, ?PaymentTerm $term, ?string $categoryId, string $description, ?Model $document): Collection
    {
        $days = $term?->installments ?: [0];
        $count = count($days);
        $base = intdiv($totalCents, $count);
        $remainder = $totalCents - $base * $count;
        $titles = collect();

        foreach (array_values($days) as $i => $day) {
            $titles->push($this->create([
                'tenant_id' => $tenantId, 'branch_id' => $branchId, 'kind' => $kind, 'person_id' => $personId, 'category_id' => $categoryId,
                'description' => $count > 1 ? "{$description} ({$this->fraction($i + 1, $count)})" : $description,
                'document_type' => $document ? Str::snake(class_basename($document)) : null, 'document_id' => $document?->getKey(),
                'installment' => $i + 1, 'installments' => $count, 'issue_date' => $issue->toDateString(),
                'due_date' => $issue->copy()->addDays((int) $day)->toDateString(),
                'amount_cents' => $base + ($i === 0 ? $remainder : 0),
            ]));
        }

        return $titles;
    }

    public function fromSale(SalesOrder $order): void
    {
        // Tributos retidos pelo tomador (ISS e federais sobre serviços) não são recebidos: o título é o líquido.
        $receivable = $order->total_cents - (int) $order->withheld_cents;
        if (! $this->enabled($order->tenant_id) || $receivable <= 0) {
            return;
        }
        $this->installments('receivable', $order->tenant_id, $order->branch_id, $order->customer_id, $receivable, $order->invoiced_at ?? now(),
            $order->payment_term_id ? PaymentTerm::query()->find($order->payment_term_id) : null,
            FinanceDefaults::categoryId($order->tenant_id, 'sales'), "Pedido de venda {$order->number}", $order);
    }

    public function fromPurchase(PurchaseOrder $order): void
    {
        if (! $this->enabled($order->tenant_id) || $order->total_cents === 0) {
            return;
        }
        $this->installments('payable', $order->tenant_id, $order->branch_id, $order->supplier_id, $order->total_cents, $order->received_at ?? now(),
            $order->payment_term_id ? PaymentTerm::query()->find($order->payment_term_id) : null,
            FinanceDefaults::categoryId($order->tenant_id, 'purchases'), "Compra {$order->number}", $order);
    }

    /**
     * Devolução: abate dos títulos em aberto do documento (dos últimos vencimentos para os primeiros);
     * o que sobrar já foi pago e vira crédito a devolver (título do tipo oposto).
     */
    public function fromReturn(ReturnDocument $return): void
    {
        if (! $this->enabled($return->tenant_id) || $return->total_cents === 0) {
            return;
        }
        $sale = $return->kind === 'sale';
        $document = $sale ? SalesOrder::query()->findOrFail($return->sales_order_id) : PurchaseOrder::query()->findOrFail($return->purchase_order_id);
        $remaining = $return->total_cents;

        $open = Title::query()->where('document_type', Str::snake(class_basename($document)))->where('document_id', $document->id)
            ->whereIn('status', ['open', 'partial'])->orderByDesc('due_date')->lockForUpdate()->get();
        foreach ($open as $title) {
            $deduct = min($remaining, $title->openCents());
            if ($deduct <= 0) {
                continue;
            }
            $title->deducted_cents += $deduct;
            $title->refreshStatus();
            $title->save();
            $remaining -= $deduct;
            if ($remaining === 0) {
                break;
            }
        }

        if ($remaining > 0) {
            $this->create([
                'tenant_id' => $return->tenant_id, 'branch_id' => $return->branch_id,
                'kind' => $sale ? 'payable' : 'receivable',
                'person_id' => $sale ? $document->customer_id : $document->supplier_id,
                'category_id' => FinanceDefaults::categoryId($return->tenant_id, $sale ? 'customer_refund' : 'supplier_credit'),
                'description' => ($sale ? 'Devolução ao cliente' : 'Crédito com fornecedor')." — devolução {$return->number}",
                'document_type' => 'return_document', 'document_id' => $return->id, 'due_date' => now()->toDateString(), 'amount_cents' => $remaining,
            ]);
        }
    }

    /** Cancela título sem baixas (com baixa, estorne antes). */
    public function cancel(Title $title): Title
    {
        if ($title->status === 'canceled') {
            return $title;
        }
        if ($title->paid_cents > 0) {
            throw ValidationException::withMessages(['status' => 'Título com baixa não pode ser cancelado: estorne as baixas antes.']);
        }

        return DB::transaction(function () use ($title) {
            $title->forceFill(['status' => 'canceled', 'canceled_at' => now()])->save();

            return $title;
        });
    }

    private function enabled(string $tenantId): bool
    {
        return in_array('financeiro', Tenant::withoutGlobalScopes()->find($tenantId)?->modules ?? [], true);
    }

    private function fraction(int $i, int $n): string
    {
        return "{$i}/{$n}";
    }
}
