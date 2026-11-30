<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\MasterData\Models\Product;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Única porta de alteração do estoque. Cada operação trava a linha do saldo (SELECT … FOR UPDATE),
 * aplica a regra de estoque negativo da empresa e grava o movimento com o saldo resultante.
 * Serviços (type service) não têm estoque: as operações são ignoradas.
 * Deve ser chamado dentro de uma transação.
 */
class StockService
{
    /** Entrada ou saída física. */
    public function move(Product $product, string $branchId, string $direction, string $reason, string $quantity, ?int $unitCostCents = null, ?Model $document = null, ?string $notes = null): ?StockMovement
    {
        if (! $this->tracks($product) || ! Quantity::isPositive($quantity)) {
            return null;
        }
        $balance = $this->lockedBalance($product, $branchId);
        $after = $direction === 'in' ? bcadd((string) $balance->quantity, $quantity, 3) : bcsub((string) $balance->quantity, $quantity, 3);

        if ($direction === 'out' && ! $this->allowsNegative($product) && bccomp($after, '0', 3) < 0) {
            throw new InsufficientStock($product->id, $product->name, (string) $balance->quantity, $quantity);
        }

        $balance->forceFill(['quantity' => $after])->save();

        return StockMovement::create([
            'tenant_id' => $product->tenant_id,
            'branch_id' => $branchId,
            'product_id' => $product->id,
            'direction' => $direction,
            'reason' => $reason,
            'quantity' => $quantity,
            'balance_after' => $after,
            'unit_cost_cents' => $unitCostCents,
            'document_type' => $document ? Str::snake(class_basename($document)) : null,
            'document_id' => $document?->getKey(),
            'notes' => $notes,
            'user_id' => Auth::id(),
        ]);
    }

    /** Reserva para pedido confirmado: exige saldo disponível (físico − reservado), salvo se a empresa permite negativo. */
    public function reserve(Product $product, string $branchId, string $quantity): void
    {
        if (! $this->tracks($product)) {
            return;
        }
        $balance = $this->lockedBalance($product, $branchId);
        if (! $this->allowsNegative($product) && bccomp($balance->available(), $quantity, 3) < 0) {
            throw new InsufficientStock($product->id, $product->name, $balance->available(), $quantity);
        }
        $balance->forceFill(['reserved' => bcadd((string) $balance->reserved, $quantity, 3)])->save();
    }

    public function release(Product $product, string $branchId, string $quantity): void
    {
        if (! $this->tracks($product)) {
            return;
        }
        $balance = $this->lockedBalance($product, $branchId);
        $reserved = bcsub((string) $balance->reserved, $quantity, 3);
        $balance->forceFill(['reserved' => bccomp($reserved, '0', 3) < 0 ? '0' : $reserved])->save();
    }

    /** Inventário: ajusta o saldo para a quantidade contada (gera movimento só se houver diferença). */
    public function count(Product $product, string $branchId, string $counted, ?string $notes = null): ?StockMovement
    {
        if (! $this->tracks($product)) {
            return null;
        }
        $current = (string) $this->lockedBalance($product, $branchId)->quantity;
        $difference = bcsub($counted, $current, 3);
        $cmp = bccomp($difference, '0', 3);

        return $cmp === 0 ? null : $this->move(
            $product, $branchId, $cmp > 0 ? 'in' : 'out', 'inventory_count', ltrim($difference, '-'), null, null,
            $notes ?? 'Contagem: '.$counted,
        );
    }

    /** Transferência entre filiais da mesma empresa (saída numa, entrada na outra). */
    public function transfer(Product $product, string $fromBranchId, string $toBranchId, string $quantity, ?string $notes = null): void
    {
        $this->move($product, $fromBranchId, 'out', 'transfer_out', $quantity, $product->cost_cents, null, $notes);
        $this->move($product, $toBranchId, 'in', 'transfer_in', $quantity, $product->cost_cents, null, $notes);
    }

    /** Quantidade física total da empresa (todas as filiais), base do custo médio. */
    public function companyQuantity(Product $product): string
    {
        return (string) (StockBalance::withoutGlobalScopes()->where('product_id', $product->id)->sum('quantity') ?: '0');
    }

    private function tracks(Product $product): bool
    {
        return $product->type === 'product';
    }

    private function allowsNegative(Product $product): bool
    {
        return (bool) Tenant::withoutGlobalScopes()->whereKey($product->tenant_id)->value('allow_negative_stock');
    }

    private function lockedBalance(Product $product, string $branchId): StockBalance
    {
        DB::statement(
            'INSERT INTO stock_balances (id, tenant_id, branch_id, product_id, quantity, reserved, created_at, updated_at)
             VALUES (?, ?, ?, ?, 0, 0, now(), now()) ON CONFLICT (branch_id, product_id) DO NOTHING',
            [(string) Str::uuid(), $product->tenant_id, $branchId, $product->id],
        );

        return StockBalance::withoutGlobalScopes()->where('branch_id', $branchId)->where('product_id', $product->id)->lockForUpdate()->firstOrFail();
    }
}
