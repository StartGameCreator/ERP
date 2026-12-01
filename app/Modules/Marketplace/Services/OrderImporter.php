<?php

namespace App\Modules\Marketplace\Services;

use App\Modules\Marketplace\Models\MarketplaceLink;
use App\Modules\MasterData\Models\Person;
use App\Modules\Trade\Models\SalesOrder;
use App\Modules\Trade\Services\SalesService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Pedido do marketplace → pedido de venda do ERP.
 * - Idempotente: o id do pedido no marketplace vira client_ref; reenvio devolve o mesmo pedido.
 * - Nunca perde a venda: se não der para confirmar (estoque, cadastro fiscal), fica em rascunho com o motivo.
 */
class OrderImporter
{
    public const CHANNEL = 'market';

    public function __construct(private SalesService $sales) {}

    /**
     * @param  array{external_id: string, customer: array<string, mixed>, items: list<array{product_id: string, quantity: string|int|float, unit_price_cents: int}>, discount_cents?: int, shipping_cents?: int, notes?: ?string}  $data
     * @return array{order: SalesOrder, created: bool, warnings: list<string>}
     */
    public function import(MarketplaceLink $link, string $branchId, array $data): array
    {
        $ref = self::ref($data['external_id']);
        if ($existing = SalesOrder::query()->where('client_ref', $ref)->first()) {
            // Reenvio de um pedido que ficou em rascunho: tenta confirmar de novo (o problema pode ter sido corrigido).
            return ['order' => $existing, 'created' => false, 'warnings' => $existing->status === 'draft' ? $this->tryConfirm($existing) : []];
        }

        try {
            $order = DB::transaction(function () use ($link, $branchId, $data, $ref) {
                $customer = $this->customer($data['customer']);
                $order = $this->sales->saveDraft(null, [
                    'type' => 'order',
                    'tenant_id' => $link->tenant_id,
                    'branch_id' => $branchId,
                    'customer_id' => $customer->id,
                    'channel' => self::CHANNEL,
                    'discount_cents' => (int) ($data['discount_cents'] ?? 0),
                    'notes' => $this->notes($data),
                    'items' => array_map(fn (array $i) => [
                        'product_id' => $i['product_id'],
                        'quantity' => (string) $i['quantity'],
                        'unit_price_cents' => (int) $i['unit_price_cents'],
                    ], $data['items']),
                ]);
                $order->forceFill(['client_ref' => $ref])->save();

                return $order;
            });
        } catch (UniqueConstraintViolationException) {
            // Dois envios simultâneos do mesmo pedido: o outro venceu.
            return ['order' => SalesOrder::query()->where('client_ref', $ref)->firstOrFail(), 'created' => false, 'warnings' => []];
        }

        $warnings = $this->tryConfirm($order);

        return ['order' => $order->fresh(), 'created' => true, 'warnings' => $warnings];
    }

    /** @return list<string> avisos (vazio = confirmado) */
    private function tryConfirm(SalesOrder $order): array
    {
        try {
            $this->sales->confirm($order);

            return [];
        } catch (Throwable $e) {
            if ($order->fresh()?->status !== 'draft') {
                report($e); // confirmou; a falha foi depois (ex.: aviso ao marketplace)

                return [];
            }
            if ($e instanceof HttpExceptionInterface && $e->getStatusCode() >= 500) {
                throw $e;
            }

            return ['Pedido ficou em rascunho: '.self::message($e)];
        }
    }

    public static function ref(string $externalId): string
    {
        return 'mkt:'.mb_substr($externalId, 0, 36);
    }

    /** @param array<string, mixed> $c */
    private function customer(array $c): Person
    {
        $document = preg_replace('/\D/', '', (string) ($c['document'] ?? '')) ?: null;
        if ($document !== null && ! in_array(strlen($document), [11, 14], true)) {
            $document = null;
        }
        $email = isset($c['email']) ? mb_strtolower(trim((string) $c['email'])) : null;

        $person = ($document ? Person::query()->where('document', $document)->first() : null)
            ?? ($email ? Person::query()->where('email', $email)->first() : null);

        $address = (array) ($c['address'] ?? []);
        $attributes = array_filter([
            'phone' => $c['phone'] ?? null,
            'zip' => isset($address['zip']) ? preg_replace('/\D/', '', (string) $address['zip']) : null,
            'street' => $address['street'] ?? null,
            'number' => $address['number'] ?? null,
            'complement' => $address['complement'] ?? null,
            'district' => $address['district'] ?? null,
            'city' => $address['city'] ?? null,
            'state' => isset($address['state']) ? mb_strtoupper(mb_substr((string) $address['state'], 0, 2)) : null,
        ], fn ($v) => $v !== null && $v !== '');

        if ($person === null) {
            return Person::create([
                'kind' => $document !== null && strlen($document) === 14 ? 'company' : 'individual',
                'name' => mb_substr((string) $c['name'], 0, 200),
                'document' => $document,
                'email' => $email,
                'roles' => ['customer'],
                'final_consumer' => true,
                'active' => true,
            ] + $attributes);
        }

        $roles = array_values(array_unique([...($person->roles ?? []), 'customer']));
        $person->fill(['roles' => $roles] + $attributes)->save();

        return $person;
    }

    /** @param array<string, mixed> $data */
    private function notes(array $data): string
    {
        $parts = [config('marketplace.name').' — pedido #'.$data['external_id']];
        if (($data['shipping_cents'] ?? 0) > 0) {
            $parts[] = 'Frete: R$ '.number_format($data['shipping_cents'] / 100, 2, ',', '.');
        }
        if (! empty($data['notes'])) {
            $parts[] = (string) $data['notes'];
        }

        return mb_substr(implode(' · ', $parts), 0, 1000);
    }

    public static function message(Throwable $e): string
    {
        if ($e instanceof ValidationException) {
            return implode(' ', array_merge(...array_values($e->errors())));
        }

        return mb_substr($e->getMessage(), 0, 300);
    }
}
