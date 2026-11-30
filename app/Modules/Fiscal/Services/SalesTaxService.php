<?php

namespace App\Modules\Fiscal\Services;

use App\Modules\Fiscal\Models\FiscalOperation;
use App\Modules\Tenants\Models\Tenant;
use App\Modules\Trade\Models\SalesOrder;
use App\Modules\Trade\Models\SalesOrderItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Tributos de orçamentos e pedidos de venda (Fase 9.3).
 *
 * - Sem o módulo "fiscal" no plano: nada é calculado (fiscal_status = none) e o total é o de sempre.
 * - Com o módulo: cada item é determinado (regras) e calculado (TaxCalculator); o desconto do documento é rateado
 *   entre os itens; os tributos vão para document_taxes; o total passa a somar ST, FCP-ST e IPI.
 * - Problema de configuração não impede salvar o rascunho (fica fiscal_status = error, com as mensagens),
 *   mas impede confirmar e faturar.
 * - Ao faturar, recalcula na data do faturamento e congela: depois disso o documento não é mais recalculado.
 */
class SalesTaxService
{
    public function __construct(
        private FiscalContextBuilder $contexts,
        private TaxDetermination $determination,
        private TaxCalculator $calculator,
    ) {}

    public function calculate(SalesOrder $order, ?Carbon $date = null): void
    {
        if ($order->taxes_frozen_at !== null) {
            return;
        }
        $order->loadMissing(['items.product', 'branch', 'customer']);
        $tenant = Tenant::withoutGlobalScopes()->find($order->tenant_id);
        DB::table('document_taxes')->where('document_type', 'sales_order')->where('document_id', $order->id)->delete();

        if (! in_array('fiscal', $tenant->modules ?? [], true)) {
            // Mesmo sem o módulo fiscal, o desconto do pedido fica rateado nos itens: a devolução reembolsa o que o
            // cliente pagou de fato (antes, sem rateio, devolvia o preço cheio).
            $shares = $this->discountShares($order);
            foreach ($order->items as $item) {
                $item->forceFill(['cfop' => null, 'order_discount_cents' => $shares[$item->id] ?? 0, 'taxes_added_cents' => 0, 'tax_memory' => null])->save();
            }
            $order->forceFill(['fiscal_status' => 'none', 'fiscal_messages' => null, 'tax_totals' => null, 'taxes_added_cents' => 0, 'withheld_cents' => 0,
                'total_cents' => $order->subtotal_cents - $order->discount_cents])->save();

            return;
        }

        $date ??= Carbon::parse($order->issue_date ?? now())->startOfDay();
        $operation = $order->fiscal_operation_id
            ? FiscalOperation::withoutGlobalScopes()->find($order->fiscal_operation_id)
            : FiscalOperation::withoutGlobalScopes()->whereNull('tenant_id')->where('kind', 'sale')->first();
        $errors = $operation === null ? ['Natureza de operação "Venda" não encontrada: rode erp:fiscal:reference seed.'] : [];
        $warnings = [];
        $totals = [];
        $added = 0;
        $withheld = 0;
        $shares = $this->discountShares($order);
        $settings = [
            'exclude_icms_from_pis_cofins' => (bool) $tenant->fiscal_exclude_icms_from_pis_cofins,
            'sn_credit_rate' => DB::table('simples_credit_rates')->where('tenant_id', $order->tenant_id)->where('period', $date->copy()->startOfMonth()->toDateString())->value('rate'),
        ];
        $rows = [];

        foreach ($order->items as $item) {
            $memory = null;
            $itemAdded = 0;
            $cfop = null;
            if ($operation !== null) {
                [$memory, $itemRows, $itemAdded, $cfop, $itemErrors, $itemWarnings, $itemWithheld] = $this->item($order, $item, $operation, $date, $shares[$item->id] ?? 0, $settings);
                foreach ($itemErrors as $e) {
                    $errors[] = "Item {$item->position} ({$item->description}): {$e}";
                }
                array_push($warnings, ...$itemWarnings);
                foreach ($itemRows as $row) {
                    $totals[$row['tax']] = ($totals[$row['tax']] ?? 0) + $row['amount_cents'];
                    $rows[] = $row + ['item_id' => $item->id];
                }
            }
            $item->forceFill(['cfop' => $cfop, 'order_discount_cents' => $shares[$item->id] ?? 0, 'taxes_added_cents' => $itemAdded, 'tax_memory' => $memory])->save();
            $added += $itemAdded;
            $withheld += $itemWithheld ?? 0;
        }

        $now = now();
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('document_taxes')->insert(array_map(fn ($r) => [
                'id' => (string) Str::uuid(), 'tenant_id' => $order->tenant_id, 'document_type' => 'sales_order', 'document_id' => $order->id,
                'item_id' => $r['item_id'], 'tax' => $r['tax'], 'code' => $r['code'], 'base_cents' => $r['base_cents'], 'rate' => $r['rate'],
                'amount_cents' => $r['amount_cents'], 'details' => $r['details'] ? json_encode($r['details']) : null, 'rule_id' => $r['rule_id'],
                'created_at' => $now, 'updated_at' => $now,
            ], $chunk));
        }

        $errors = array_values(array_unique($errors));
        $order->forceFill([
            'fiscal_operation_id' => $operation?->id,
            'fiscal_status' => $errors === [] ? 'ok' : 'error',
            'fiscal_messages' => ['errors' => $errors, 'warnings' => array_values(array_unique($warnings))],
            'tax_totals' => $totals,
            'taxes_added_cents' => $errors === [] ? $added : 0,
            'withheld_cents' => $errors === [] ? $withheld : 0,
            'total_cents' => $order->subtotal_cents - $order->discount_cents + ($errors === [] ? $added : 0),
        ])->save();
    }

    /** Confirmar e faturar exigem tributação completa. */
    public function ensureComplete(SalesOrder $order): void
    {
        if ($order->fiscal_status === 'error') {
            $errors = $order->fiscal_messages['errors'] ?? [];
            throw ValidationException::withMessages(['fiscal' => ['A tributação está incompleta: '.($errors[0] ?? 'revise as regras fiscais.'), ...array_slice($errors, 1)]]);
        }
    }

    /** Recalcula na data do faturamento e congela o resultado. */
    public function freeze(SalesOrder $order): void
    {
        $this->calculate($order, now()->startOfDay());
        $this->ensureComplete($order);
        if ($order->fiscal_status !== 'none') {
            $order->forceFill(['taxes_frozen_at' => now()])->save();
        }
    }

    /**
     * @param  array{exclude_icms_from_pis_cofins: bool, sn_credit_rate: ?string}  $settings
     * @return array{0: ?array<string, mixed>, 1: list<array<string, mixed>>, 2: int, 3: ?string, 4: list<string>, 5: list<string>, 6: int}
     */
    private function item(SalesOrder $order, SalesOrderItem $item, FiscalOperation $operation, Carbon $date, int $share, array $settings): array
    {
        try {
            $context = $this->contexts->build($operation, $order->branch, $item->product, $order->customer, $date, $order->channel === 'pos');
        } catch (ValidationException $e) {
            return [['errors' => array_values(array_map(fn ($m) => $m[0], $e->errors()))], [], 0, null, array_values(array_map(fn ($m) => $m[0], $e->errors())), [], 0];
        }
        $determined = $this->determination->determine($context);
        if ($determined['errors'] !== []) {
            return [['determination' => $determined], [], 0, $determined['cfop']['code'] ?? null, $determined['errors'], $determined['warnings'], 0];
        }
        // Valor dos produtos = o gravado no item (líquido do item + desconto do item).
        $calc = $this->calculator->calculate($determined, [
            'gross_cents' => $item->total_cents + $item->discount_cents,
            'discount_cents' => $item->discount_cents + $share,
            'quantity' => (string) $item->quantity,
        ] + $settings);

        return [
            ['determination' => $determined, 'steps' => $calc['memory']],
            $calc['rows'], $calc['added_cents'], $determined['cfop']['code'] ?? null, $calc['errors'], $determined['warnings'], $calc['withheld_cents'],
        ];
    }

    /**
     * Rateio do desconto do documento entre os itens, proporcional ao valor líquido de cada um; os centavos
     * que sobram do arredondamento vão para o item de maior valor (o total sempre fecha).
     *
     * @return array<string, int>
     */
    private function discountShares(SalesOrder $order): array
    {
        $discount = (int) $order->discount_cents;
        $base = $order->items->sum('total_cents');
        if ($discount === 0 || $base === 0) {
            return [];
        }
        $shares = [];
        foreach ($order->items as $item) {
            $shares[$item->id] = intdiv($discount * $item->total_cents, $base);
        }
        $largest = $order->items->sortByDesc('total_cents')->first();
        $shares[$largest->id] += $discount - array_sum($shares);

        return $shares;
    }
}
