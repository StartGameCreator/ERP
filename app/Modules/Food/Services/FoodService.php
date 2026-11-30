<?php

namespace App\Modules\Food\Services;

use App\Modules\Audit\Services\AuditService;
use App\Modules\Food\Models\FoodTab;
use App\Modules\Food\Models\FoodTabItem;
use App\Modules\Food\Models\FoodTable;
use App\Modules\Food\Models\ModifierGroup;
use App\Modules\MasterData\Models\Product;
use App\Modules\MasterData\Services\PriceResolver;
use App\Modules\Pos\Services\PosService;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Restaurante (Fase 11A): comandas por mesa (ou avulsas), itens com opções/adicionais, envio para a produção
 * (cozinha, bar…) com a situação de cada item, conta com taxa de serviço e divisão por pessoas e o fechamento, que
 * vira uma venda do PDV (estoque, financeiro, NFC-e e pagamentos — inclusive Pix com QR e maquininha).
 */
class FoodService
{
    /** Ordem da produção: cada item só avança para a próxima situação. */
    private const NEXT = ['sent' => 'preparing', 'preparing' => 'ready', 'ready' => 'delivered'];

    /** Ordem da entrega (delivery e retirada; na retirada "saiu" = pronto para o cliente buscar). */
    private const DELIVERY_NEXT = ['received' => 'preparing', 'preparing' => 'dispatched', 'dispatched' => 'delivered'];

    public function __construct(private PriceResolver $prices, private PosService $pos) {}

    /**
     * Abre a comanda. kind: table (mesa ou avulsa no salão), counter (balcão), delivery (com endereço e taxa de entrega)
     * ou takeout (retirada). Delivery e retirada pedem o cliente e entram no quadro de pedidos.
     *
     * @param  array{kind?: string, customer_name?: ?string, customer_phone?: ?string, address?: ?array<string, ?string>, delivery_fee_cents?: ?int}  $extra
     */
    public function open(Tenant $tenant, Branch $branch, ?string $tableId, ?string $label, int $people, array $extra = []): FoodTab
    {
        $kind = $extra['kind'] ?? 'table';
        $table = $tableId ? FoodTable::query()->where('branch_id', $branch->id)->where('active', true)->find($tableId) : null;
        if ($tableId && $table === null) {
            throw ValidationException::withMessages(['table_id' => 'Mesa não encontrada nesta filial.']);
        }
        $remote = in_array($kind, ['delivery', 'takeout'], true);
        if ($remote && trim((string) ($extra['customer_name'] ?? '')) === '') {
            throw ValidationException::withMessages(['customer_name' => 'Informe o nome do cliente.']);
        }
        if ($kind === 'delivery') {
            $address = $extra['address'] ?? [];
            if (trim((string) ($extra['customer_phone'] ?? '')) === '' || trim((string) ($address['street'] ?? '')) === '' || trim((string) ($address['district'] ?? '')) === '') {
                throw ValidationException::withMessages(['address' => 'Para entrega, informe telefone, rua e bairro.']);
            }
        }
        $label = $remote ? ($label ?: $extra['customer_name']) : $label;
        if ($table === null && trim((string) $label) === '') {
            throw ValidationException::withMessages(['label' => 'Informe a mesa ou um nome para a comanda.']);
        }

        return DB::transaction(function () use ($tenant, $branch, $table, $label, $people, $kind, $extra, $remote) {
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['food_tab:'.$tenant->id]);
            $number = (int) FoodTab::query()->where('tenant_id', $tenant->id)->max('number') + 1;

            return FoodTab::create([
                'tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'number' => $number, 'table_id' => $table?->id, 'label' => $label ? mb_substr(trim($label), 0, 80) : null,
                'people' => max(1, $people), 'status' => 'open', 'opened_by' => Auth::id(), 'opened_at' => now(), 'kind' => $kind,
                // Taxa de serviço só no salão; taxa de entrega só no delivery (padrão da empresa, ajustável).
                'service_fee_pct' => $kind === 'table' ? ($tenant->food_service_fee_pct ?? 10) : 0,
                'customer_name' => $remote ? mb_substr(trim((string) $extra['customer_name']), 0, 120) : null,
                'customer_phone' => $extra['customer_phone'] ?? null, 'address' => $kind === 'delivery' ? $extra['address'] : null,
                'delivery_fee_cents' => $kind === 'delivery' ? (int) ($extra['delivery_fee_cents'] ?? $tenant->food_delivery_fee_cents ?? 0) : 0,
                'delivery_status' => $remote ? 'received' : null,
            ]);
        });
    }

    /**
     * Lança itens: preço = preço do produto (tabela padrão) + soma das opções escolhidas. Cada grupo de opções do
     * produto respeita o mínimo e o máximo de escolhas.
     *
     * @param  list<array{product_id: string, quantity: string|int|float, modifier_ids?: list<string>, notes?: ?string}>  $items
     */
    public function addItems(FoodTab $tab, array $items): FoodTab
    {
        $this->ensureOpen($tab);
        DB::transaction(function () use ($tab, $items) {
            foreach ($items as $i => $row) {
                $product = Product::query()->where('active', true)->find($row['product_id'])
                    ?? throw ValidationException::withMessages(["items.{$i}.product_id" => 'Produto não encontrado ou inativo.']);
                $quantity = (float) $row['quantity'];
                if ($quantity <= 0) {
                    throw ValidationException::withMessages(["items.{$i}.quantity" => 'Quantidade deve ser maior que zero.']);
                }
                $chosen = $this->modifiers($product, $row['modifier_ids'] ?? [], $i);
                FoodTabItem::create([
                    'tenant_id' => $tab->tenant_id, 'tab_id' => $tab->id, 'product_id' => $product->id, 'description' => mb_substr($product->name, 0, 200),
                    'quantity' => number_format($quantity, 3, '.', ''), 'unit_price_cents' => $this->prices->priceFor($product)['price_cents'] + array_sum(array_column($chosen, 'price_cents')),
                    'modifiers' => $chosen ?: null, 'notes' => isset($row['notes']) ? mb_substr(trim((string) $row['notes']), 0, 200) ?: null : null,
                    'station' => $product->kitchen_station ?: 'cozinha', 'status' => 'pending', 'user_id' => Auth::id(),
                ]);
            }
        });

        return $tab->refresh();
    }

    /** Manda para a produção os itens ainda não enviados. @return int quantos foram enviados */
    public function send(FoodTab $tab): int
    {
        $this->ensureOpen($tab);
        $sent = FoodTabItem::query()->where('tab_id', $tab->id)->where('status', 'pending')->update(['status' => 'sent', 'sent_at' => now(), 'updated_at' => now()]);
        if ($sent > 0 && $tab->delivery_status === 'received') {
            $tab->forceFill(['delivery_status' => 'preparing'])->save();
        }

        return $sent;
    }

    /** Avança o pedido de entrega/retirada (recebido → em preparo → saiu/pronto → entregue). Pode ser depois de pago. */
    public function advanceDelivery(FoodTab $tab, ?string $driver = null): FoodTab
    {
        if ($tab->status === 'canceled' || $tab->delivery_status === null) {
            throw ValidationException::withMessages(['tab' => 'Este pedido não é de entrega ou retirada.']);
        }
        $next = self::DELIVERY_NEXT[$tab->delivery_status] ?? throw ValidationException::withMessages(['tab' => 'Pedido já entregue.']);
        $values = ['delivery_status' => $next];
        if ($next === 'dispatched') {
            $values += ['dispatched_at' => now(), 'driver' => $driver ? mb_substr($driver, 0, 80) : $tab->driver];
        }
        if ($next === 'delivered') {
            $values['delivered_at'] = now();
        }
        $tab->forceFill($values)->save();

        return $tab;
    }

    /** Avança o item na produção (enviado → preparando → pronto → entregue). */
    public function advance(FoodTabItem $item): FoodTabItem
    {
        $next = self::NEXT[$item->status] ?? throw ValidationException::withMessages(['status' => 'Este item não está na produção.']);
        $item->forceFill(['status' => $next] + ($next === 'ready' ? ['ready_at' => now()] : []))->save();

        return $item;
    }

    /** Cancela um item. Já enviado para a produção: exige motivo (fica registrado na auditoria). */
    public function cancelItem(FoodTabItem $item, ?string $reason): FoodTabItem
    {
        $this->ensureOpen(FoodTab::query()->findOrFail($item->tab_id));
        if ($item->status === 'canceled') {
            return $item;
        }
        if ($item->status !== 'pending' && trim((string) $reason) === '') {
            throw ValidationException::withMessages(['reason' => 'O item já foi para a produção: informe o motivo do cancelamento.']);
        }
        $item->forceFill(['status' => 'canceled', 'cancel_reason' => $reason ? mb_substr($reason, 0, 255) : null])->save();
        AuditService::record('food_item.canceled', null, [], ['item_id' => $item->id, 'tab_id' => $item->tab_id, 'description' => $item->description, 'reason' => $reason]);

        return $item;
    }

    /** Troca a comanda de mesa (ou tira da mesa). */
    public function transfer(FoodTab $tab, ?string $tableId): FoodTab
    {
        $this->ensureOpen($tab);
        if ($tableId !== null && ! FoodTable::query()->where('branch_id', $tab->branch_id)->where('active', true)->whereKey($tableId)->exists()) {
            throw ValidationException::withMessages(['table_id' => 'Mesa não encontrada nesta filial.']);
        }
        $tab->forceFill(['table_id' => $tableId])->save();

        return $tab;
    }

    /**
     * Conta: itens (sem os cancelados), taxa de serviço (% da comanda, opcional), taxa de entrega e o valor por pessoa.
     *
     * @return array{items_cents: int, service_fee_pct: string, service_fee_cents: int, delivery_fee_cents: int, total_cents: int, people: int, per_person_cents: int, pending_kitchen: int}
     */
    public function bill(FoodTab $tab, bool $withFee = true, ?int $people = null): array
    {
        $items = FoodTabItem::query()->where('tab_id', $tab->id)->where('status', '!=', 'canceled')->get();
        $sum = (int) $items->sum(fn (FoodTabItem $i) => $i->totalCents());
        $fee = $withFee ? (int) round($sum * (float) $tab->service_fee_pct / 100) : 0;
        $delivery = (int) $tab->delivery_fee_cents;
        $people = max(1, $people ?? $tab->people);

        return ['items_cents' => $sum, 'service_fee_pct' => (string) $tab->service_fee_pct, 'service_fee_cents' => $fee, 'delivery_fee_cents' => $delivery,
            'total_cents' => $sum + $fee + $delivery, 'people' => $people, 'per_person_cents' => (int) ceil(($sum + $fee + $delivery) / $people),
            'pending_kitchen' => $items->whereIn('status', ['pending', 'sent', 'preparing'])->count()];
    }

    /**
     * Fecha a conta: vira uma venda do PDV (pedido faturado, estoque, títulos, NFC-e) com a taxa de serviço por fora.
     * Itens iguais (mesmo produto e preço) são somados numa linha da venda.
     *
     * @param  array<string, mixed>  $data  os mesmos campos do PDV (cash_session_id, payments, document, customer_*) + with_service_fee
     * @return array<string, mixed> o resultado da venda do PDV
     */
    public function close(Tenant $tenant, FoodTab $tab, array $data): array
    {
        $this->ensureOpen($tab);
        $bill = $this->bill($tab, (bool) ($data['with_service_fee'] ?? true));
        $lines = [];
        foreach (FoodTabItem::query()->where('tab_id', $tab->id)->where('status', '!=', 'canceled')->get() as $item) {
            $key = $item->product_id.'|'.$item->unit_price_cents;
            $lines[$key] ??= ['product_id' => $item->product_id, 'quantity' => '0', 'unit_price_cents' => $item->unit_price_cents, 'discount_cents' => 0];
            $lines[$key]['quantity'] = bcadd($lines[$key]['quantity'], (string) $item->quantity, 3);
        }
        if ($lines === []) {
            throw ValidationException::withMessages(['tab' => 'A comanda não tem itens: cancele-a em vez de fechar.']);
        }

        return DB::transaction(function () use ($tenant, $tab, $data, $bill, $lines) {
            $tab = FoodTab::query()->lockForUpdate()->findOrFail($tab->id);
            $this->ensureOpen($tab);
            $result = $this->pos->sell($tenant, [
                'branch_id' => $tab->branch_id, 'cash_session_id' => $data['cash_session_id'] ?? null, 'customer_document' => $data['customer_document'] ?? null,
                'customer_name' => $data['customer_name'] ?? null, 'document' => $data['document'] ?? 'nfce', 'items' => array_values($lines),
                'payments' => $data['payments'], 'service_fee_cents' => $bill['service_fee_cents'], 'delivery_fee_cents' => $bill['delivery_fee_cents'],
            ]);
            $tab->forceFill(['status' => 'closed', 'closed_at' => now(), 'sales_order_id' => $result['order']->id])->save();

            return $result;
        });
    }

    public function cancel(FoodTab $tab, string $reason): FoodTab
    {
        $this->ensureOpen($tab);
        if (FoodTabItem::query()->where('tab_id', $tab->id)->whereNotIn('status', ['pending', 'canceled'])->exists()) {
            throw ValidationException::withMessages(['tab' => 'Há itens já enviados para a produção: cancele-os (com motivo) antes de cancelar a comanda.']);
        }
        FoodTabItem::query()->where('tab_id', $tab->id)->where('status', 'pending')->update(['status' => 'canceled', 'cancel_reason' => $reason, 'updated_at' => now()]);
        $tab->forceFill(['status' => 'canceled', 'cancel_reason' => mb_substr($reason, 0, 255), 'closed_at' => now()])->save();
        AuditService::record('food_tab.canceled', null, [], ['tab_id' => $tab->id, 'number' => $tab->number, 'reason' => $reason]);

        return $tab;
    }

    /** @param  list<string>  $ids @return list<array{id: string, group: string, name: string, price_cents: int}> */
    private function modifiers(Product $product, array $ids, int $index): array
    {
        $groups = ModifierGroup::query()->with('modifiers')->where('product_id', $product->id)->orderBy('position')->get();
        $chosen = [];
        foreach ($groups as $group) {
            $picked = $group->modifiers->where('active', true)->whereIn('id', $ids);
            if ($picked->count() < $group->min_choices || $picked->count() > $group->max_choices) {
                $range = $group->min_choices === $group->max_choices ? (string) $group->min_choices : "{$group->min_choices} a {$group->max_choices}";
                throw ValidationException::withMessages(["items.{$index}.modifier_ids" => "{$product->name}: escolha {$range} em \"{$group->name}\"."]);
            }
            foreach ($picked as $m) {
                $chosen[] = ['id' => $m->id, 'group' => $group->name, 'name' => $m->name, 'price_cents' => $m->price_cents];
            }
        }
        if (count($chosen) !== count(array_unique($ids))) {
            throw ValidationException::withMessages(["items.{$index}.modifier_ids" => "{$product->name}: há opção que não é deste produto."]);
        }

        return $chosen;
    }

    private function ensureOpen(FoodTab $tab): void
    {
        if ($tab->status !== 'open') {
            throw ValidationException::withMessages(['tab' => "A comanda {$tab->number} já foi ".($tab->status === 'closed' ? 'fechada' : 'cancelada').'.']);
        }
    }
}
