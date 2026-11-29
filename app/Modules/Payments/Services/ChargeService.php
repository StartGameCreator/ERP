<?php

namespace App\Modules\Payments\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Services\BillingService;
use App\Modules\Finance\Models\Title;
use App\Modules\Finance\Services\SettlementService;
use App\Modules\MasterData\Models\Person;
use App\Modules\Payments\Gateways\GatewayRejected;
use App\Modules\Payments\Gateways\GatewayUnavailable;
use App\Modules\Payments\Gateways\PaymentGateway;
use App\Modules\Payments\Models\PaymentAccount;
use App\Modules\Payments\Models\PaymentCharge;
use App\Modules\Payments\Models\PaymentTerminal;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Cobranças do HUB (Fase 10A): gera Pix, boleto ou link de cartão no provedor para um título a receber (da empresa)
 * ou uma fatura da plataforma (do revendedor ou da plataforma); acompanha o pagamento (aviso do provedor ou consulta)
 * e, quando pago, dá a baixa sozinho: no título (lançamento na conta financeira da conta de recebimento) ou na fatura
 * (reativa a assinatura). Uma cobrança pendente por título/fatura: para trocar o meio, cancele a atual.
 */
class ChargeService
{
    /** Intervalo da consulta de segurança, em minutos, por meio. */
    private const CHECK_MINUTES = ['pix' => 2, 'card_link' => 10, 'boleto' => 60, 'point' => 1];

    /** Situações da intenção na maquininha que encerram a cobrança sem pagamento. */
    private const POINT_CLOSED = ['CANCELED' => 'canceled', 'ABANDONED' => 'canceled', 'ERROR' => 'failed'];

    public function __construct(private PaymentGateway $gateway, private SettlementService $settlements, private BillingService $billing) {}

    public function forTitle(Title $title, string $method): PaymentCharge
    {
        if ($title->kind !== 'receivable' || ! in_array($title->status, ['open', 'partial'], true)) {
            throw ValidationException::withMessages(['title' => 'Só títulos a receber em aberto podem ser cobrados.']);
        }
        $account = $this->usableAccount(PaymentAccountService::of($title->tenant_id, null), $method);
        $person = $title->person_id ? Person::withoutGlobalScopes()->find($title->person_id) : null;
        if ($person === null) {
            throw ValidationException::withMessages(['title' => 'O título não tem cliente: cadastre o cliente para gerar a cobrança.']);
        }
        $due = Carbon::parse($title->due_date);

        return $this->create($account, $method, 'title', $title->id, $title->openCents(), "Título {$title->number}: {$title->description}", [
            'name' => $person->name, 'email' => $person->email, 'document' => $person->document, 'zip' => $person->zip, 'street' => $person->street,
            'number' => $person->number, 'district' => $person->district, 'city' => $person->city, 'uf' => $person->state,
        ], $due, ['tenant_id' => $title->tenant_id]);
    }

    public function forInvoice(Invoice $invoice, string $method): PaymentCharge
    {
        if ($invoice->status !== 'open') {
            throw ValidationException::withMessages(['invoice' => 'Só faturas em aberto podem ser cobradas.']);
        }
        // Vendedor: o revendedor (fatura de empresa) ou a plataforma (fatura de revendedor). Cliente = quem paga.
        $sellerReseller = $invoice->tenant_id !== null ? $invoice->reseller_id : null;
        $account = $this->usableAccount(PaymentAccountService::of(null, $sellerReseller), $method);
        if ($invoice->tenant_id !== null) {
            $tenant = Tenant::withoutGlobalScopes()->findOrFail($invoice->tenant_id);
            $hq = Branch::withoutGlobalScopes()->where('tenant_id', $tenant->id)->orderByDesc('is_headquarters')->first();
            $address = $hq?->address ?? [];
            $payer = ['name' => $tenant->legal_name, 'email' => $this->tenantEmail($tenant->id), 'document' => $tenant->tax_id, 'zip' => $address['zip'] ?? null,
                'street' => $address['street'] ?? null, 'number' => $address['number'] ?? null, 'district' => $address['district'] ?? null,
                'city' => $address['city'] ?? null, 'uf' => $hq?->uf ?? ($address['state'] ?? null)];
            $customer = ['customer_tenant_id' => $tenant->id];
        } else {
            $reseller = Reseller::withoutGlobalScopes()->findOrFail($invoice->reseller_id);
            $payer = ['name' => $reseller->name, 'email' => $reseller->contact_email, 'document' => null, 'zip' => null, 'street' => null, 'number' => null,
                'district' => null, 'city' => null, 'uf' => $reseller->uf];
            $customer = ['customer_reseller_id' => $reseller->id];
        }

        return $this->create($account, $method, 'invoice', $invoice->id, (int) $invoice->amount_cents, "Fatura {$invoice->number}", $payer,
            Carbon::parse($invoice->due_at), ['reseller_id' => $sellerReseller] + $customer);
    }

    /**
     * Cobrança do PDV (10B), antes de a venda existir: Pix com QR na tela ou cartão na maquininha Point da filial.
     * Paga, ela fica "paga" sem baixa; a venda que a usar faz a baixa do título dela ({@see consumeForPos}).
     *
     * @param  array{name?: ?string, email?: ?string, document?: ?string}  $payer
     */
    public function forPos(string $tenantId, string $branchId, string $method, int $amount, ?string $terminalId, string $cardType = 'credit_card', int $installments = 1, array $payer = []): PaymentCharge
    {
        $account = $this->usableAccount(PaymentAccountService::of($tenantId, null), 'pix', checkMethod: $method === 'pix');
        $intent = (string) Str::uuid();
        $owner = ['tenant_id' => $tenantId];
        if ($method === 'pix') {
            $payer += ['name' => null, 'email' => null, 'document' => null];

            return $this->create($account, 'pix', 'pos', $intent, $amount, 'Venda no PDV', [
                'name' => $payer['name'] ?: 'Consumidor', 'email' => $payer['email'] ?: $this->tenantEmail($tenantId), 'document' => $payer['document'],
                'zip' => null, 'street' => null, 'number' => null, 'district' => null, 'city' => null, 'uf' => null,
            ], now(), $owner);
        }
        $terminal = PaymentTerminal::query()->where('tenant_id', $tenantId)->where('branch_id', $branchId)->where('active', true)->find($terminalId);
        if ($terminal === null) {
            throw ValidationException::withMessages(['terminal_id' => 'Escolha uma maquininha ativa desta filial.']);
        }
        if ($amount < 100) {
            throw ValidationException::withMessages(['amount_cents' => 'A maquininha aceita cobranças a partir de R$ 1,00.']);
        }
        $id = (string) Str::uuid();
        try {
            $intentId = $this->gateway->createPointIntent($account, $terminal->device_id, $id, $amount, 'Venda no PDV', $cardType, $installments);
        } catch (GatewayUnavailable $e) {
            throw ValidationException::withMessages(['method' => 'O Mercado Pago não respondeu. Tente de novo ou use outra forma de pagamento.']);
        } catch (GatewayRejected $e) {
            throw ValidationException::withMessages(['method' => $e->getMessage()]);
        }
        $charge = (new PaymentCharge)->forceFill($owner + ['id' => $id, 'account_id' => $account->id, 'payable_type' => 'pos', 'payable_id' => $intent, 'method' => 'point',
            'amount_cents' => $amount, 'status' => 'pending', 'provider_id' => $intentId, 'provider_status' => 'OPEN', 'terminal_id' => $terminal->id,
            'expires_at' => now()->addMinutes(10), 'next_check_at' => now()->addMinute(), 'user_id' => Auth::id()]);
        $charge->save();
        AuditService::record('payment_charge.created', null, [], ['charge_id' => $charge->id, 'payable' => 'pos', 'method' => 'point', 'amount_cents' => $amount]);

        return $charge;
    }

    /**
     * A venda do PDV usa a cobrança paga: baixa do título dela na conta financeira da conta de recebimento e a
     * cobrança passa a apontar para o título (ou para o pedido, sem o financeiro).
     */
    public function consumeForPos(PaymentCharge $charge, ?Title $title, string $orderId): void
    {
        $values = ['payable_type' => $title ? 'title' : 'sales_order', 'payable_id' => $title?->id ?? $orderId];
        if ($title !== null) {
            $account = PaymentAccount::query()->findOrFail($charge->account_id);
            if ($account->financial_account_id === null) {
                throw ValidationException::withMessages(['payments' => 'A conta de recebimento não tem conta financeira para a baixa: configure em Pagamentos.']);
            }
            $values['settlement_id'] = $this->settlements->settle($title, [
                'account_id' => $account->financial_account_id, 'paid_at' => ($charge->paid_at ?? now())->toDateString(), 'principal_cents' => $title->openCents(),
                'interest_cents' => 0, 'fine_cents' => 0, 'discount_cents' => 0,
            ])->id;
        }
        $charge->forceFill($values)->save();
    }

    /**
     * Consulta o provedor e aplica o resultado (usado pelo aviso e pela consulta de segurança).
     * $paymentId: o pagamento citado no aviso (nulo = consulta pela própria cobrança).
     */
    public function refresh(PaymentCharge $charge, ?string $paymentId = null): PaymentCharge
    {
        if ($charge->status !== 'pending' && $paymentId === null) {
            return $charge;
        }
        $account = PaymentAccount::query()->findOrFail($charge->account_id);
        if ($charge->method === 'point' && $paymentId === null) {
            return $this->refreshPoint($charge, $account);
        }
        try {
            if ($paymentId !== null) {
                $payments = array_filter([$this->gateway->payment($account, $paymentId)]);
            } elseif ($charge->method === 'card_link') {
                $payments = $this->gateway->paymentsByReference($account, $charge->id);
            } else {
                $payments = array_filter([$this->gateway->payment($account, (string) $charge->provider_id)]);
            }
        } catch (GatewayUnavailable|GatewayRejected $e) {
            $charge->forceFill(['error' => mb_substr($e->getMessage(), 0, 500), 'next_check_at' => now()->addMinutes(15)])->save();

            return $charge;
        }
        // Só vale pagamento desta cobrança (a referência é o id dela).
        $payments = array_values(array_filter($payments, fn ($p) => ($p['reference'] ?? null) === $charge->id));
        $approved = collect($payments)->first(fn ($p) => $p['status'] === 'approved');
        $latest = $payments[0] ?? null;

        if ($approved !== null && $charge->status === 'pending') {
            return $this->markPaid($charge, $approved);
        }
        if ($latest !== null && in_array($latest['status'], ['refunded', 'charged_back'], true) && $charge->status === 'paid') {
            $charge->forceFill(['status' => 'refunded', 'provider_status' => $latest['status'],
                'error' => 'Pagamento estornado no provedor: estorne a baixa no financeiro se for o caso.'])->save();
            AuditService::record('payment_charge.refunded', null, [], ['charge_id' => $charge->id]);

            return $charge;
        }
        if ($charge->status !== 'pending') {
            return $charge;
        }
        $status = $latest['status'] ?? null;
        $values = ['provider_status' => $status ?? $charge->provider_status, 'error' => null, 'next_check_at' => now()->addMinutes(self::CHECK_MINUTES[$charge->method])];
        if ($charge->method !== 'card_link' && $status === 'cancelled') {
            $values['status'] = $charge->expires_at?->isPast() ? 'expired' : 'canceled';
            $values['next_check_at'] = null;
        } elseif ($charge->method !== 'card_link' && $status === 'rejected') {
            $values['status'] = 'failed';
            $values['next_check_at'] = null;
        } elseif ($charge->expires_at !== null && $charge->expires_at->copy()->addDay()->isPast()) {
            // Passou um dia do vencimento sem pagamento: a cobrança vence (boleto pode compensar até 3 dias úteis
            // depois do pagamento; a consulta segue pela referência se o cliente pagar tarde).
            $values['status'] = $charge->method === 'boleto' && $charge->expires_at->copy()->addDays(5)->isFuture() ? 'pending' : 'expired';
        }
        $charge->forceFill($values)->save();

        return $charge;
    }

    /** Maquininha: a intenção terminou (pagamento) ou foi cancelada/abandonada/com erro na maquininha. */
    private function refreshPoint(PaymentCharge $charge, PaymentAccount $account): PaymentCharge
    {
        try {
            $intent = $this->gateway->pointIntent($account, (string) $charge->provider_id);
            $payment = $intent['state'] === 'FINISHED' && $intent['payment_id'] ? $this->gateway->payment($account, $intent['payment_id']) : null;
        } catch (GatewayUnavailable|GatewayRejected $e) {
            $charge->forceFill(['error' => mb_substr($e->getMessage(), 0, 500), 'next_check_at' => now()->addMinute()])->save();

            return $charge;
        }
        if ($payment !== null && $payment['status'] === 'approved') {
            return $this->markPaid($charge, $payment);
        }
        $closed = self::POINT_CLOSED[$intent['state']] ?? ($payment !== null ? 'failed' : null);
        $charge->forceFill(['provider_status' => $intent['state'], 'status' => $closed ?? 'pending', 'next_check_at' => $closed ? null : now()->addMinute(),
            'error' => $closed === 'failed' ? 'Pagamento recusado na maquininha.' : null])->save();

        return $charge;
    }

    public function cancel(PaymentCharge $charge): PaymentCharge
    {
        if ($charge->status !== 'pending') {
            throw ValidationException::withMessages(['charge' => 'Só cobranças aguardando pagamento podem ser canceladas.']);
        }
        $charge = $this->refresh($charge); // se já foi paga, não cancela
        if ($charge->status !== 'pending') {
            throw ValidationException::withMessages(['charge' => 'A cobrança mudou de situação no provedor: '.PaymentCharge::STATUSES[$charge->status].'.']);
        }
        try {
            $account = PaymentAccount::query()->findOrFail($charge->account_id);
            $charge->method === 'point'
                ? $this->gateway->cancelPointIntent($account, (string) PaymentTerminal::query()->find($charge->terminal_id)?->device_id, (string) $charge->provider_id)
                : $this->gateway->cancel($account, $charge->method, (string) $charge->provider_id);
        } catch (GatewayUnavailable $e) {
            throw ValidationException::withMessages(['charge' => 'O Mercado Pago não respondeu. Tente de novo em alguns minutos.']);
        } catch (GatewayRejected $e) {
            throw ValidationException::withMessages(['charge' => $e->getMessage()]);
        }
        $charge->forceFill(['status' => 'canceled', 'next_check_at' => null])->save();
        AuditService::record('payment_charge.canceled', null, [], ['charge_id' => $charge->id]);

        return $charge;
    }

    /** @param  array<string, ?string>  $payer @param  array<string, ?string>  $owner */
    private function create(PaymentAccount $account, string $method, string $type, string $payableId, int $amount, string $description, array $payer, Carbon $due, array $owner): PaymentCharge
    {
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Não há valor em aberto para cobrar.']);
        }
        if (PaymentCharge::query()->where('payable_type', $type)->where('payable_id', $payableId)->where('status', 'pending')->exists()) {
            throw ValidationException::withMessages(['method' => 'Já existe uma cobrança aguardando pagamento: cancele-a para gerar outra.']);
        }
        if (empty($payer['email'])) {
            throw ValidationException::withMessages(['method' => 'Informe o e-mail do cliente: o Mercado Pago exige para gerar a cobrança.']);
        }
        $expires = match ($method) {
            'pix' => now()->addMinutes($account->pix_minutes),
            'boleto' => $due->copy()->endOfDay()->isFuture() && $due->greaterThanOrEqualTo(now()->addDay()->startOfDay()) ? $due->copy()->endOfDay() : now()->addDays($account->boleto_days)->endOfDay(),
            default => now()->addDays(7),
        };
        $id = (string) Str::uuid();
        $notify = str_starts_with((string) config('app.url'), 'https://') ? PaymentAccountService::webhookUrl($account) : null;
        $request = ['reference' => $id, 'amount_cents' => $amount, 'description' => $description, 'expires_at' => $expires->toIso8601String(), 'notification_url' => $notify, 'payer' => $payer];
        try {
            $result = match ($method) {
                'pix' => $this->gateway->createPix($account, $request),
                'boleto' => $this->gateway->createBoleto($account, $request),
                default => $this->gateway->createCardLink($account, $request),
            };
        } catch (GatewayUnavailable $e) {
            throw ValidationException::withMessages(['method' => 'O Mercado Pago não respondeu. Tente de novo em alguns minutos.']);
        } catch (GatewayRejected $e) {
            throw ValidationException::withMessages(['method' => $e->getMessage()]);
        }
        // O id da cobrança é a referência enviada ao provedor: grava exatamente o mesmo.
        $charge = (new PaymentCharge)->forceFill($owner + [
            'id' => $id, 'account_id' => $account->id, 'payable_type' => $type, 'payable_id' => $payableId, 'method' => $method, 'amount_cents' => $amount,
            'status' => 'pending', 'provider_id' => $result['provider_id'], 'provider_status' => $result['provider_status'] ?? null,
            'pix_code' => $result['pix_code'] ?? null, 'pix_qr_base64' => $result['pix_qr_base64'] ?? null, 'boleto_url' => $result['boleto_url'] ?? null,
            'boleto_barcode' => $result['boleto_barcode'] ?? null, 'checkout_url' => $result['checkout_url'] ?? null,
            'expires_at' => isset($result['expires_at']) ? Carbon::parse($result['expires_at']) : $expires,
            'next_check_at' => now()->addMinutes(self::CHECK_MINUTES[$method]), 'user_id' => Auth::id(),
        ]);
        $charge->save();
        AuditService::record('payment_charge.created', null, [], ['charge_id' => $charge->id, 'payable' => "{$type}:{$payableId}", 'method' => $method, 'amount_cents' => $amount]);

        return $charge;
    }

    /** @param  array{id: string, status: string, amount_cents: int, fee_cents: int, paid_at: ?string, method: ?string}  $payment */
    private function markPaid(PaymentCharge $charge, array $payment): PaymentCharge
    {
        $paidAt = $payment['paid_at'] ? Carbon::parse($payment['paid_at']) : now();
        $values = ['status' => 'paid', 'paid_at' => $paidAt, 'paid_cents' => $payment['amount_cents'], 'fee_cents' => $payment['fee_cents'],
            'provider_status' => 'approved', 'next_check_at' => null, 'error' => null];
        if ($charge->method === 'card_link') {
            $values['provider_id'] = $payment['id'];
        }
        DB::transaction(function () use ($charge, $payment, $paidAt, &$values) {
            $charge = PaymentCharge::query()->lockForUpdate()->findOrFail($charge->id);
            if ($charge->status !== 'pending') {
                return; // outro processo já aplicou
            }
            try {
                // PDV: a venda ainda não existe; a baixa sai quando a venda usar a cobrança (consumeForPos).
                $values['settlement_id'] = match ($charge->payable_type) {
                    'title' => $this->settleTitle($charge, $payment['amount_cents'], $paidAt),
                    'invoice' => $this->payInvoice($charge, $paidAt),
                    default => null,
                };
            } catch (Throwable $e) {
                // Pago no provedor, mas a baixa não pôde ser feita (título já baixado à mão, conta financeira removida…).
                $values['error'] = mb_substr('Pagamento recebido, mas a baixa automática falhou: '.self::reason($e).' Faça a baixa manual.', 0, 500);
            }
            $charge->forceFill($values)->save();
            AuditService::record('payment_charge.paid', null, [], ['charge_id' => $charge->id, 'paid_cents' => $payment['amount_cents'], 'provider_id' => $payment['id']]);
        });

        return $charge->refresh();
    }

    private function settleTitle(PaymentCharge $charge, int $paid, Carbon $paidAt): ?string
    {
        $title = Title::withoutGlobalScopes()->findOrFail($charge->payable_id);
        $account = PaymentAccount::query()->findOrFail($charge->account_id);
        $open = $title->openCents();
        $principal = min($paid, $open);

        return $this->settlements->settle($title, [
            'account_id' => $account->financial_account_id, 'paid_at' => $paidAt->toDateString(), 'principal_cents' => $principal,
            // O que o cliente pagou além do aberto entra como juros; o valor cobrado já é o combinado (sem multa automática).
            'interest_cents' => max(0, $paid - $principal), 'fine_cents' => 0, 'discount_cents' => 0,
        ])->id;
    }

    private function payInvoice(PaymentCharge $charge, Carbon $paidAt): ?string
    {
        $invoice = Invoice::withoutGlobalScopes()->findOrFail($charge->payable_id);
        $this->billing->markPaid($invoice, ['pix' => 'pix', 'boleto' => 'boleto', 'card_link' => 'cartao'][$charge->method], $paidAt, "Mercado Pago {$charge->provider_id}", null);

        return null;
    }

    private function usableAccount(?PaymentAccount $account, string $method, bool $checkMethod = true): PaymentAccount
    {
        if ($account === null || ! $account->active || ! $account->hasToken()) {
            throw ValidationException::withMessages(['method' => 'Configure a conta de recebimento (Mercado Pago) em Pagamentos antes de gerar cobranças.']);
        }
        if ($checkMethod && ! in_array($method, $account->methods ?? [], true)) {
            throw ValidationException::withMessages(['method' => 'Este meio de pagamento não está habilitado na conta de recebimento.']);
        }

        return $account;
    }

    private function tenantEmail(string $tenantId): ?string
    {
        return User::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('status', 'active')->orderBy('created_at')->value('email');
    }

    private static function reason(Throwable $e): string
    {
        return $e instanceof ValidationException ? collect($e->errors())->flatten()->first() : $e->getMessage();
    }
}
