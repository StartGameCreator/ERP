<?php

namespace App\Modules\Payments\Gateways;

use App\Modules\Payments\Models\PaymentAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * Mercado Pago (API v1): Pix e boleto pela API de pagamentos; cartão pelo Checkout Pro (preferência → link).
 * Cada empresa usa o próprio access token (o dinheiro cai na conta dela). Sandbox = credenciais de teste (TEST-…).
 * Aviso (webhook): cabeçalho x-signature "ts=…,v1=…" = HMAC-SHA256 de "id:{data.id};request-id:{x-request-id};ts:{ts};"
 * com a chave secreta configurada no painel do Mercado Pago.
 */
class MercadoPagoGateway implements PaymentGateway
{
    private const API = 'https://api.mercadopago.com';

    /** Boleto registrado do Mercado Pago (Bradesco). */
    private const BOLETO = 'bolbradesco';

    public function check(PaymentAccount $account): array
    {
        $response = $this->send(fn (PendingRequest $http) => $http->get(self::API.'/users/me'), $account, reject: false);
        if (! $response->successful()) {
            return ['ok' => false, 'message' => 'Credencial recusada pelo Mercado Pago ('.$response->status().'): confira o access token.'];
        }
        $test = str_starts_with((string) $account->access_token, 'TEST-');

        return ['ok' => true, 'message' => 'Conectado à conta '.($response->json('nickname') ?? $response->json('id')).($test ? ' (credencial de teste)' : '')];
    }

    public function createPix(PaymentAccount $account, array $request): array
    {
        $json = $this->send(fn (PendingRequest $http) => $http->withHeaders(['X-Idempotency-Key' => $request['reference']])
            ->post(self::API.'/v1/payments', $this->paymentBody($request, 'pix')), $account)->json();

        return ['provider_id' => (string) $json['id'], 'provider_status' => $json['status'] ?? null,
            'pix_code' => data_get($json, 'point_of_interaction.transaction_data.qr_code'),
            'pix_qr_base64' => data_get($json, 'point_of_interaction.transaction_data.qr_code_base64'),
            'checkout_url' => data_get($json, 'point_of_interaction.transaction_data.ticket_url'),
            'expires_at' => $json['date_of_expiration'] ?? $request['expires_at']];
    }

    public function createBoleto(PaymentAccount $account, array $request): array
    {
        $payer = $request['payer'];
        foreach (['document' => 'CPF/CNPJ', 'zip' => 'CEP', 'street' => 'endereço', 'city' => 'cidade', 'uf' => 'UF'] as $field => $label) {
            if (empty($payer[$field])) {
                throw new GatewayRejected("Para boleto, informe o {$label} do cliente no cadastro.");
            }
        }
        $body = $this->paymentBody($request, self::BOLETO);
        $body['payer']['address'] = ['zip_code' => preg_replace('/\D/', '', (string) $payer['zip']), 'street_name' => $payer['street'], 'street_number' => $payer['number'] ?: 'S/N',
            'neighborhood' => $payer['district'] ?: 'Centro', 'city' => $payer['city'], 'federal_unit' => $payer['uf']];
        $json = $this->send(fn (PendingRequest $http) => $http->withHeaders(['X-Idempotency-Key' => $request['reference']])
            ->post(self::API.'/v1/payments', $body), $account)->json();

        return ['provider_id' => (string) $json['id'], 'provider_status' => $json['status'] ?? null,
            'boleto_url' => data_get($json, 'transaction_details.external_resource_url'), 'boleto_barcode' => data_get($json, 'barcode.content'),
            'expires_at' => $json['date_of_expiration'] ?? $request['expires_at']];
    }

    public function createCardLink(PaymentAccount $account, array $request): array
    {
        $json = $this->send(fn (PendingRequest $http) => $http->post(self::API.'/checkout/preferences', array_filter([
            'items' => [['id' => $request['reference'], 'title' => mb_substr($request['description'], 0, 250), 'quantity' => 1, 'currency_id' => 'BRL',
                'unit_price' => $request['amount_cents'] / 100]],
            'external_reference' => $request['reference'],
            'notification_url' => $request['notification_url'],
            'payer' => array_filter(['name' => $request['payer']['name'], 'email' => $request['payer']['email']]),
            // Só cartão: Pix e boleto têm cobrança própria (evita pagamento em dobro pelo link).
            'payment_methods' => ['excluded_payment_types' => [['id' => 'ticket'], ['id' => 'bank_transfer'], ['id' => 'atm']], 'installments' => 12],
            'expires' => true, 'expiration_date_to' => Carbon::parse($request['expires_at'])->format('Y-m-d\TH:i:s.vP'),
        ], fn ($v) => $v !== null)), $account)->json();

        return ['provider_id' => (string) $json['id'], 'provider_status' => 'link',
            'checkout_url' => $account->environment === 'sandbox' ? ($json['sandbox_init_point'] ?? $json['init_point'] ?? null) : ($json['init_point'] ?? null),
            'expires_at' => $request['expires_at']];
    }

    public function payment(PaymentAccount $account, string $paymentId): ?array
    {
        $response = $this->send(fn (PendingRequest $http) => $http->get(self::API.'/v1/payments/'.urlencode($paymentId)), $account, reject: false);
        if ($response->status() === 404) {
            return null;
        }
        if (! $response->successful()) {
            throw new GatewayRejected('Consulta recusada pelo Mercado Pago ('.$response->status().').');
        }

        return self::normalize($response->json());
    }

    public function paymentsByReference(PaymentAccount $account, string $reference): array
    {
        $json = $this->send(fn (PendingRequest $http) => $http->get(self::API.'/v1/payments/search', ['external_reference' => $reference, 'sort' => 'date_created', 'criteria' => 'desc']), $account)->json();

        return array_map(self::normalize(...), $json['results'] ?? []);
    }

    public function cancel(PaymentAccount $account, string $method, string $providerId): void
    {
        $method === 'card_link'
            ? $this->send(fn (PendingRequest $http) => $http->put(self::API.'/checkout/preferences/'.urlencode($providerId), ['expires' => true, 'expiration_date_to' => now()->format('Y-m-d\TH:i:s.vP')]), $account)
            : $this->send(fn (PendingRequest $http) => $http->put(self::API.'/v1/payments/'.urlencode($providerId), ['status' => 'cancelled']), $account);
    }

    public function pointDevices(PaymentAccount $account): array
    {
        $json = $this->send(fn (PendingRequest $http) => $http->get(self::API.'/point/integration-api/devices', ['limit' => 50]), $account)->json();

        return array_map(fn ($d) => ['id' => (string) $d['id'], 'operating_mode' => $d['operating_mode'] ?? null], $json['devices'] ?? []);
    }

    public function createPointIntent(PaymentAccount $account, string $deviceId, string $reference, int $amountCents, string $description, string $type, int $installments): string
    {
        // Valor em centavos (inteiro), como a API do Point pede.
        $json = $this->send(fn (PendingRequest $http) => $http->post(self::API.'/point/integration-api/devices/'.rawurlencode($deviceId).'/payment-intents', [
            'amount' => $amountCents, 'description' => mb_substr($description, 0, 60),
            'payment' => ['type' => $type, 'installments' => $installments, 'installments_cost' => 'seller'],
            'additional_info' => ['external_reference' => $reference, 'print_on_terminal' => true],
        ]), $account)->json();

        return (string) $json['id'];
    }

    public function pointIntent(PaymentAccount $account, string $intentId): array
    {
        $json = $this->send(fn (PendingRequest $http) => $http->get(self::API.'/point/integration-api/payment-intents/'.rawurlencode($intentId)), $account)->json();

        return ['state' => (string) ($json['state'] ?? 'OPEN'), 'payment_id' => isset($json['payment']['id']) ? (string) $json['payment']['id'] : null];
    }

    public function cancelPointIntent(PaymentAccount $account, string $deviceId, string $intentId): void
    {
        $this->send(fn (PendingRequest $http) => $http->delete(self::API.'/point/integration-api/devices/'.rawurlencode($deviceId).'/payment-intents/'.rawurlencode($intentId)), $account);
    }

    public function verifyWebhook(PaymentAccount $account, array $headers, array $query, string $body): bool
    {
        $secret = (string) $account->webhook_secret;
        $signature = $headers['x-signature'] ?? '';
        if ($secret === '' || $signature === '') {
            return false;
        }
        $parts = [];
        foreach (explode(',', $signature) as $piece) {
            [$key, $value] = array_pad(explode('=', trim($piece), 2), 2, '');
            $parts[$key] = $value;
        }
        $id = $query['data.id'] ?? (string) (json_decode($body, true)['data']['id'] ?? '');
        $manifest = 'id:'.strtolower($id).';request-id:'.($headers['x-request-id'] ?? '').';ts:'.($parts['ts'] ?? '').';';

        return isset($parts['v1']) && hash_equals(hash_hmac('sha256', $manifest, $secret), $parts['v1']);
    }

    public function webhookPaymentId(array $query, string $body): ?string
    {
        $json = json_decode($body, true) ?? [];
        $type = $json['type'] ?? $query['type'] ?? $query['topic'] ?? null;
        if ($type !== 'payment') {
            return null;
        }
        $id = $query['data.id'] ?? $json['data']['id'] ?? $query['id'] ?? null;

        return $id !== null ? (string) $id : null;
    }

    /** @param  array<string, mixed>  $request @return array<string, mixed> */
    private function paymentBody(array $request, string $method): array
    {
        $payer = $request['payer'];
        $document = preg_replace('/\D/', '', (string) $payer['document']);
        [$first, $last] = array_pad(explode(' ', trim($payer['name']), 2), 2, '');

        return array_filter([
            'transaction_amount' => $request['amount_cents'] / 100,
            'description' => mb_substr($request['description'], 0, 250),
            'payment_method_id' => $method,
            'external_reference' => $request['reference'],
            'notification_url' => $request['notification_url'],
            'date_of_expiration' => Carbon::parse($request['expires_at'])->format('Y-m-d\TH:i:s.vP'),
            'payer' => array_filter([
                'email' => $payer['email'], 'first_name' => $first, 'last_name' => $last ?: $first,
                'identification' => $document !== '' ? ['type' => strlen($document) === 14 ? 'CNPJ' : 'CPF', 'number' => $document] : null,
            ]),
        ], fn ($v) => $v !== null);
    }

    /** @param  array<string, mixed>  $json @return array{id: string, status: string, reference: ?string, amount_cents: int, net_cents: ?int, fee_cents: int, paid_at: ?string, method: ?string} */
    private static function normalize(array $json): array
    {
        $fees = array_sum(array_map(fn ($f) => (float) ($f['amount'] ?? 0), $json['fee_details'] ?? []));

        return ['id' => (string) $json['id'], 'status' => (string) $json['status'], 'reference' => $json['external_reference'] ?? null,
            'amount_cents' => (int) round(((float) ($json['transaction_amount'] ?? 0)) * 100),
            'net_cents' => isset($json['transaction_details']['net_received_amount']) ? (int) round($json['transaction_details']['net_received_amount'] * 100) : null,
            'fee_cents' => (int) round($fees * 100), 'paid_at' => $json['date_approved'] ?? null, 'method' => $json['payment_type_id'] ?? null];
    }

    /** @param  callable(PendingRequest): Response  $call */
    private function send(callable $call, PaymentAccount $account, bool $reject = true): Response
    {
        try {
            $response = $call(Http::withToken((string) $account->access_token)->acceptJson()->asJson()->timeout(20));
        } catch (ConnectionException $e) {
            throw new GatewayUnavailable('Sem comunicação com o Mercado Pago: '.mb_substr($e->getMessage(), 0, 300), 0, $e);
        }
        if ($response->serverError()) {
            throw new GatewayUnavailable('Mercado Pago indisponível (HTTP '.$response->status().').');
        }
        if ($reject && $response->clientError()) {
            $cause = $response->json('cause.0.description') ?? $response->json('message') ?? 'pedido recusado';
            throw new GatewayRejected("Mercado Pago recusou: {$cause}");
        }

        return $response;
    }
}
