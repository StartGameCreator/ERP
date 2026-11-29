<?php

namespace App\Modules\Payments\Services;

use App\Modules\Payments\Gateways\PaymentGateway;
use App\Modules\Payments\Jobs\ProcessPaymentWebhookJob;
use App\Modules\Payments\Models\PaymentAccount;
use App\Modules\Payments\Models\PaymentCharge;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Avisos dos provedores. O endpoint público só GUARDA o aviso e põe na fila (responde rápido, sem depender de
 * usuário logado); o processamento, já como sistema, confere a assinatura com o segredo da conta, consulta o
 * pagamento no provedor (nunca confia no conteúdo do aviso) e aplica na cobrança.
 */
class WebhookService
{
    public function __construct(private PaymentGateway $gateway, private ChargeService $charges) {}

    /** @param  array<string, string>  $headers @param  array<string, string>  $query */
    public function receive(string $provider, string $accountId, array $headers, array $query, string $body): string
    {
        $id = (string) Str::uuid();
        DB::table('payment_webhooks')->insert(['id' => $id, 'provider' => $provider, 'account_id' => Str::isUuid($accountId) ? $accountId : null,
            'headers' => json_encode($headers), 'query' => json_encode($query), 'body' => mb_substr($body, 0, 65000), 'status' => 'received', 'created_at' => now(), 'updated_at' => now()]);
        ProcessPaymentWebhookJob::dispatch($id);

        return $id;
    }

    public function process(string $webhookId): void
    {
        $hook = DB::table('payment_webhooks')->where('id', $webhookId)->first();
        if ($hook === null || $hook->status !== 'received') {
            return;
        }
        $finish = fn (string $status, string $message) => DB::table('payment_webhooks')->where('id', $webhookId)
            ->update(['status' => $status, 'message' => mb_substr($message, 0, 500), 'processed_at' => now(), 'updated_at' => now()]);
        $account = $hook->account_id ? PaymentAccount::query()->find($hook->account_id) : null;
        if ($account === null) {
            $finish('rejected', 'Conta de recebimento desconhecida.');

            return;
        }
        $headers = json_decode($hook->headers, true) ?? [];
        $query = json_decode($hook->query, true) ?? [];
        if (! $this->gateway->verifyWebhook($account, $headers, $query, $hook->body)) {
            $finish('rejected', 'Assinatura do aviso inválida (confira a chave secreta do webhook).');

            return;
        }
        $paymentId = $this->gateway->webhookPaymentId($query, $hook->body);
        if ($paymentId === null) {
            $finish('ignored', 'Aviso que não é de pagamento.');

            return;
        }
        $payment = $this->gateway->payment($account, $paymentId);
        $charge = $payment && $payment['reference'] ? PaymentCharge::query()->where('account_id', $account->id)->find($payment['reference']) : null;
        if ($charge === null) {
            $finish('ignored', "Pagamento {$paymentId} sem cobrança deste sistema.");

            return;
        }
        $this->charges->refresh($charge, $paymentId);
        $finish('processed', "Cobrança {$charge->id}: ".PaymentCharge::STATUSES[$charge->fresh()->status]);
    }
}
