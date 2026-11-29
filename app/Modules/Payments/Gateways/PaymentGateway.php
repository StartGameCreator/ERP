<?php

namespace App\Modules\Payments\Gateways;

use App\Modules\Payments\Models\PaymentAccount;

/**
 * Provedor de pagamentos do HUB. Valores em centavos; datas em ISO-8601.
 * Falha de comunicação lança GatewayUnavailable; recusa do provedor (dados inválidos, credencial errada) lança
 * GatewayRejected com a mensagem dele. Nos testes: tests/Support/FakePaymentGateway.
 *
 * @phpstan-type ChargeRequest array{reference: string, amount_cents: int, description: string, expires_at: string,
 *     notification_url: ?string, payer: array{name: string, email: ?string, document: ?string, zip: ?string, street: ?string,
 *     number: ?string, district: ?string, city: ?string, uf: ?string}}
 * @phpstan-type ChargeResult array{provider_id: string, provider_status: ?string, pix_code?: ?string, pix_qr_base64?: ?string,
 *     boleto_url?: ?string, boleto_barcode?: ?string, checkout_url?: ?string, expires_at?: ?string}
 * @phpstan-type ProviderPayment array{id: string, status: string, reference: ?string, amount_cents: int, net_cents: ?int,
 *     fee_cents: int, paid_at: ?string, method: ?string}
 */
interface PaymentGateway
{
    /** Confere a credencial. @return array{ok: bool, message: string} */
    public function check(PaymentAccount $account): array;

    /** @param ChargeRequest $request @return ChargeResult */
    public function createPix(PaymentAccount $account, array $request): array;

    /** @param ChargeRequest $request @return ChargeResult */
    public function createBoleto(PaymentAccount $account, array $request): array;

    /** Link de pagamento (checkout do provedor, cartão em até 12x). @param ChargeRequest $request @return ChargeResult */
    public function createCardLink(PaymentAccount $account, array $request): array;

    /** @return ?ProviderPayment */
    public function payment(PaymentAccount $account, string $paymentId): ?array;

    /** Pagamentos ligados à referência (id da cobrança), do mais recente ao mais antigo. @return list<ProviderPayment> */
    public function paymentsByReference(PaymentAccount $account, string $reference): array;

    /** Cancela o Pix/boleto ou expira o link. */
    public function cancel(PaymentAccount $account, string $method, string $providerId): void;

    /** Confere a assinatura do aviso (webhook) com o segredo da conta. @param array<string, string> $headers @param array<string, string> $query */
    public function verifyWebhook(PaymentAccount $account, array $headers, array $query, string $body): bool;

    /** Id do pagamento citado no aviso (nulo quando o aviso não é de pagamento). @param array<string, string> $query */
    public function webhookPaymentId(array $query, string $body): ?string;
}
