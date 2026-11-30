<?php

namespace Tests\Support;

use App\Modules\Payments\Gateways\GatewayRejected;
use App\Modules\Payments\Gateways\GatewayUnavailable;
use App\Modules\Payments\Gateways\MercadoPagoGateway;
use App\Modules\Payments\Gateways\PaymentGateway;
use App\Modules\Payments\Models\PaymentAccount;

/**
 * Mercado Pago simulado: cria Pix/boleto/link sem rede e guarda os pagamentos; os testes "pagam" com pay().
 * A conferência da assinatura do aviso é a do gateway real (HMAC), para testar o webhook de verdade.
 */
class FakePaymentGateway implements PaymentGateway
{
    public bool $online = true;

    public ?string $reject = null;

    /** @var array<string, array<string, mixed>> id do pagamento → pagamento */
    public array $payments = [];

    /** @var list<array{0: string, 1: array<string, mixed>}> */
    public array $requests = [];

    /** @var array<string, array{state: string, payment_id: ?string, device: string, reference: string, amount_cents: int, type: string}> intenções na maquininha */
    public array $intents = [];

    private int $sequence = 1000;

    public function check(PaymentAccount $account): array
    {
        $this->guard();

        return str_starts_with((string) $account->access_token, 'TEST-') ? ['ok' => true, 'message' => 'Conectado à conta LOJA_TESTE (credencial de teste)']
            : ['ok' => false, 'message' => 'Credencial recusada pelo Mercado Pago (401): confira o access token.'];
    }

    public function createPix(PaymentAccount $account, array $request): array
    {
        $id = $this->store('pix', $request);

        return ['provider_id' => $id, 'provider_status' => 'pending', 'pix_code' => "00020126580014br.gov.bcb.pix0136{$id}5204000053039865802BR", 'pix_qr_base64' => 'iVBORw0KGgo=',
            'checkout_url' => "https://www.mercadopago.com.br/payments/{$id}/ticket", 'expires_at' => $request['expires_at']];
    }

    public function createBoleto(PaymentAccount $account, array $request): array
    {
        if (empty($request['payer']['document']) || empty($request['payer']['zip'])) {
            throw new GatewayRejected('Para boleto, informe o CPF/CNPJ do cliente no cadastro.');
        }
        $id = $this->store('boleto', $request);

        return ['provider_id' => $id, 'provider_status' => 'pending', 'boleto_url' => "https://www.mercadopago.com.br/payments/{$id}/ticket?caller_id=1",
            'boleto_barcode' => '23793381286000000000000000000000000000000000000', 'expires_at' => $request['expires_at']];
    }

    public function createCardLink(PaymentAccount $account, array $request): array
    {
        $this->guard();
        $this->requests[] = ['card_link', $request];

        return ['provider_id' => 'pref-'.$request['reference'], 'provider_status' => 'link', 'checkout_url' => 'https://sandbox.mercadopago.com.br/checkout/v1/redirect?pref_id=pref-1',
            'expires_at' => $request['expires_at']];
    }

    public function payment(PaymentAccount $account, string $paymentId): ?array
    {
        $this->guard();

        return $this->payments[$paymentId] ?? null;
    }

    public function paymentsByReference(PaymentAccount $account, string $reference): array
    {
        $this->guard();

        return array_values(array_reverse(array_filter($this->payments, fn ($p) => $p['reference'] === $reference)));
    }

    public function cancel(PaymentAccount $account, string $method, string $providerId): void
    {
        $this->guard();
        if (isset($this->payments[$providerId])) {
            $this->payments[$providerId]['status'] = 'cancelled';
        }
    }

    public function pointDevices(PaymentAccount $account): array
    {
        $this->guard();

        return [['id' => 'PAX_A910__SMARTPOS1', 'operating_mode' => 'PDV'], ['id' => 'GERTEC_MP35P__8701', 'operating_mode' => 'STANDALONE']];
    }

    public function createPointIntent(PaymentAccount $account, string $deviceId, string $reference, int $amountCents, string $description, string $type, int $installments): string
    {
        $this->guard();
        $id = 'intent-'.++$this->sequence;
        $this->intents[$id] = ['state' => 'OPEN', 'payment_id' => null, 'device' => $deviceId, 'reference' => $reference, 'amount_cents' => $amountCents, 'type' => $type];

        return $id;
    }

    public function pointIntent(PaymentAccount $account, string $intentId): array
    {
        $this->guard();

        return ['state' => $this->intents[$intentId]['state'], 'payment_id' => $this->intents[$intentId]['payment_id']];
    }

    public function cancelPointIntent(PaymentAccount $account, string $deviceId, string $intentId): void
    {
        $this->guard();
        $this->intents[$intentId]['state'] = 'CANCELED';
    }

    /** O cliente passa o cartão na maquininha: a intenção termina e vira um pagamento aprovado. */
    public function swipe(string $intentId, string $status = 'approved'): string
    {
        $intent = $this->intents[$intentId];
        $id = (string) ++$this->sequence;
        $this->payments[$id] = ['id' => $id, 'status' => $status, 'reference' => $intent['reference'], 'amount_cents' => $intent['amount_cents'],
            'net_cents' => null, 'fee_cents' => 50, 'paid_at' => now()->toIso8601String(), 'method' => $intent['type']];
        $this->intents[$intentId]['state'] = $status === 'approved' ? 'FINISHED' : 'ERROR';
        $this->intents[$intentId]['payment_id'] = $id;

        return $id;
    }

    public function verifyWebhook(PaymentAccount $account, array $headers, array $query, string $body): bool
    {
        return (new MercadoPagoGateway)->verifyWebhook($account, $headers, $query, $body);
    }

    public function webhookPaymentId(array $query, string $body): ?string
    {
        return (new MercadoPagoGateway)->webhookPaymentId($query, $body);
    }

    /** O cliente paga: aprova o Pix/boleto da cobrança ou cria o pagamento de cartão do link. Devolve o id do pagamento. */
    public function pay(string $chargeId, ?int $cents = null, string $status = 'approved'): string
    {
        $existing = collect($this->payments)->first(fn ($p) => $p['reference'] === $chargeId && $p['status'] === 'pending');
        $id = $existing['id'] ?? (string) ++$this->sequence;
        $this->payments[$id] = ['id' => $id, 'status' => $status, 'reference' => $chargeId, 'amount_cents' => $cents ?? $existing['amount_cents'] ?? 0,
            'net_cents' => null, 'fee_cents' => 99, 'paid_at' => $status === 'approved' ? now()->toIso8601String() : null, 'method' => $existing['method'] ?? 'credit_card'];

        return $id;
    }

    /** Assinatura x-signature como o Mercado Pago gera. @return array<string, string> */
    public static function signedHeaders(string $secret, string $paymentId, string $requestId = 'req-1'): array
    {
        $ts = (string) now()->timestamp;
        $hash = hash_hmac('sha256', "id:{$paymentId};request-id:{$requestId};ts:{$ts};", $secret);

        return ['x-signature' => "ts={$ts},v1={$hash}", 'x-request-id' => $requestId];
    }

    /** @param  array<string, mixed>  $request */
    private function store(string $method, array $request): string
    {
        $this->guard();
        $this->requests[] = [$method, $request];
        $id = (string) ++$this->sequence;
        $this->payments[$id] = ['id' => $id, 'status' => 'pending', 'reference' => $request['reference'], 'amount_cents' => $request['amount_cents'],
            'net_cents' => null, 'fee_cents' => 0, 'paid_at' => null, 'method' => $method === 'pix' ? 'bank_transfer' : 'ticket'];

        return $id;
    }

    private function guard(): void
    {
        if (! $this->online) {
            throw new GatewayUnavailable('Tempo esgotado (simulado)');
        }
        if ($this->reject !== null) {
            throw new GatewayRejected($this->reject);
        }
    }
}
