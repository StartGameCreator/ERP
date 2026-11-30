<?php

namespace Tests\Feature\Payments;

use App\Modules\Billing\Enums\BillingCycle;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\Plan;
use App\Modules\Billing\Services\BillingService;
use App\Modules\Finance\Models\Title;
use App\Modules\Payments\Models\PaymentAccount;
use App\Modules\Payments\Models\PaymentCharge;
use App\Modules\Tenants\Models\Reseller;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\TenancyHelpers;
use Tests\Feature\Finance\FinanceTestCase;
use Tests\Support\FakePaymentGateway;

/**
 * HUB de pagamentos (10A) com o Mercado Pago simulado: conta de recebimento, Pix/boleto/link para títulos a receber
 * com baixa automática (consulta de segurança e webhook assinado) e cobrança das faturas da plataforma.
 */
class PaymentHubTest extends FinanceTestCase
{
    use TenancyHelpers;

    private const SECRET = 'segredo-do-webhook';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant->forceFill(['modules' => ['estoque', 'financeiro', 'pagamentos']])->save();
        $this->customer->forceFill(['email' => 'ana@example.com', 'document' => '52998224725', 'zip' => '74000000', 'street' => 'Rua 1', 'number' => '10',
            'district' => 'Centro', 'city' => 'Goiânia', 'state' => 'GO'])->save();
    }

    private function configure(array $extra = []): void
    {
        $this->putJson('/api/v1/payments/account', $extra + ['environment' => 'sandbox', 'access_token' => 'TEST-123', 'webhook_secret' => self::SECRET,
            'financial_account_id' => $this->bank->id, 'methods' => ['pix', 'boleto', 'card_link'], 'boleto_days' => 3, 'pix_minutes' => 60])->assertOk();
    }

    private function charge(Title $title, string $method): array
    {
        return $this->postJson('/api/v1/payments/charges/title', ['title_id' => $title->id, 'method' => $method])->assertCreated()->json('data');
    }

    private function webhook(string $paymentId, string $secret = self::SECRET): void
    {
        $account = PaymentAccount::query()->where('tenant_id', $this->tenant->id)->sole();
        $this->withHeaders(FakePaymentGateway::signedHeaders($secret, $paymentId))
            ->postJson("/api/v1/webhooks/payments/mercadopago/{$account->id}?data.id={$paymentId}&type=payment", ['type' => 'payment', 'action' => 'payment.updated', 'data' => ['id' => $paymentId]])
            ->assertOk();
    }

    public function test_conta_de_recebimento_guarda_credencial_sem_devolver_e_confere_no_provedor(): void
    {
        $this->putJson('/api/v1/payments/account', ['environment' => 'sandbox', 'access_token' => 'TEST-123', 'methods' => ['pix'], 'boleto_days' => 3, 'pix_minutes' => 60])
            ->assertStatus(422)->assertJsonValidationErrors(['financial_account_id'], 'error.details');
        $this->putJson('/api/v1/payments/account', ['environment' => 'production', 'access_token' => 'TEST-123', 'financial_account_id' => $this->bank->id,
            'methods' => ['pix'], 'boleto_days' => 3, 'pix_minutes' => 60])->assertStatus(422)->assertJsonValidationErrors(['access_token'], 'error.details');

        $this->configure();
        $account = $this->getJson('/api/v1/payments/account')->assertOk()->assertJsonMissingPath('data.account.access_token')->json('data.account');
        $this->assertSame([true, true, 'ok'], [$account['has_access_token'], $account['has_webhook_secret'], $account['last_check']['status']]);
        $this->assertStringEndsWith("/api/v1/webhooks/payments/mercadopago/{$account['id']}", $account['webhook_url']);
        $this->assertStringNotContainsString('TEST-123', (string) DB::table('payment_accounts')->value('access_token')); // criptografado
        // Sem novo token, mantém o guardado.
        $this->configure(['access_token' => '', 'methods' => ['pix']]);
        $this->assertSame('TEST-123', PaymentAccount::query()->sole()->access_token);
    }

    public function test_pix_do_titulo_e_baixado_pela_consulta_de_seguranca(): void
    {
        $this->configure();
        $title = $this->title(['amount_cents' => 150_00, 'person_id' => $this->customer->id]);
        $pix = $this->charge($title, 'pix');
        $this->assertSame(['pending', 150_00], [$pix['status'], $pix['amount_cents']]);
        $this->assertStringStartsWith('000201', $pix['pix_code']);
        $this->assertSame('ana@example.com', $this->payments->requests[0][1]['payer']['email']);
        $this->postJson('/api/v1/payments/charges/title', ['title_id' => $title->id, 'method' => 'boleto'])->assertStatus(422)
            ->assertJsonValidationErrors(['method' => 'Já existe uma cobrança aguardando pagamento: cancele-a para gerar outra.'], 'error.details');

        $this->payments->pay($pix['id']);
        $this->artisan('erp:payments:sync')->assertSuccessful(); // ainda não é hora de consultar
        $this->assertSame('pending', PaymentCharge::query()->sole()->status);
        $this->travel(3)->minutes();
        $this->artisan('erp:payments:sync')->assertSuccessful();

        $charge = PaymentCharge::query()->sole();
        $this->assertSame(['paid', 150_00, 99], [$charge->status, $charge->paid_cents, $charge->fee_cents]);
        $this->assertNotNull($charge->settlement_id);
        $this->assertSame('paid', $title->fresh()->status);
        $this->assertSame(150_00, $this->balance($this->bank));
    }

    public function test_webhook_assinado_da_baixa_na_hora_e_assinatura_errada_e_recusada(): void
    {
        $this->configure();
        $title = $this->title(['amount_cents' => 80_00, 'person_id' => $this->customer->id]);
        $pix = $this->charge($title, 'pix');
        $paymentId = $this->payments->pay($pix['id']);

        $this->webhook($paymentId, 'segredo-errado');
        $this->assertSame(['rejected', 'open'], [DB::table('payment_webhooks')->value('status'), $title->fresh()->status]);

        $this->webhook($paymentId);
        $this->assertSame(1, DB::table('payment_webhooks')->where('status', 'processed')->count());
        $this->assertSame('paid', $title->fresh()->status);
        $this->assertSame(80_00, $this->balance($this->bank));
        // Aviso repetido não baixa de novo.
        $this->webhook($paymentId);
        $this->assertSame(80_00, $this->balance($this->bank));
    }

    public function test_boleto_exige_documento_e_endereco_e_link_de_cartao_pago_a_maior_vira_juros(): void
    {
        $this->configure();
        $this->customer->forceFill(['document' => null])->save();
        $title = $this->title(['amount_cents' => 100_00, 'person_id' => $this->customer->id]);
        $this->postJson('/api/v1/payments/charges/title', ['title_id' => $title->id, 'method' => 'boleto'])->assertStatus(422)
            ->assertJsonValidationErrors(['method' => 'Para boleto, informe o CPF/CNPJ do cliente no cadastro.'], 'error.details');

        $link = $this->charge($title, 'card_link');
        $this->assertStringContainsString('checkout', $link['checkout_url']);
        $this->payments->pay($link['id'], 102_00); // cliente pagou no cartão com acréscimo
        $this->postJson("/api/v1/payments/charges/{$link['id']}/refresh")->assertOk()->assertJsonPath('data.status', 'paid');
        $title->refresh();
        $this->assertSame(['paid', 100_00, 2_00], [$title->status, $title->paid_cents, $title->interest_cents]);
    }

    public function test_cancelar_cobranca_e_titulo_ja_baixado_a_mao_avisa(): void
    {
        $this->configure();
        $title = $this->title(['amount_cents' => 50_00, 'person_id' => $this->customer->id]);
        $pix = $this->charge($title, 'pix');
        $this->postJson("/api/v1/payments/charges/{$pix['id']}/cancel")->assertOk()->assertJsonPath('data.status', 'canceled');

        $again = $this->charge($title, 'pix');
        $this->settle($title, ['principal_cents' => 50_00])->assertCreated(); // baixado à mão no caixa
        $this->payments->pay($again['id']);
        $charge = $this->postJson("/api/v1/payments/charges/{$again['id']}/refresh")->assertOk()->json('data');
        $this->assertSame('paid', $charge['status']);
        $this->assertStringContainsString('a baixa automática falhou: Este título não está em aberto.', $charge['error']);
        $this->assertSame(50_00, $this->balance($this->bank)); // não baixou em dobro
    }

    public function test_sem_conta_ou_sem_o_modulo_nao_cobra(): void
    {
        $title = $this->title(['amount_cents' => 10_00, 'person_id' => $this->customer->id]);
        $this->postJson('/api/v1/payments/charges/title', ['title_id' => $title->id, 'method' => 'pix'])->assertStatus(422)
            ->assertJsonValidationErrors(['method' => 'Configure a conta de recebimento (Mercado Pago) em Pagamentos antes de gerar cobranças.'], 'error.details');
        $this->tenant->forceFill(['modules' => ['estoque', 'financeiro']])->save();
        $this->postJson('/api/v1/payments/charges/title', ['title_id' => $title->id, 'method' => 'pix'])->assertForbidden();
    }

    public function test_fatura_da_empresa_cobrada_pelo_revendedor_e_paga_reativa_a_assinatura(): void
    {
        $reseller = Reseller::query()->findOrFail($this->tenant->reseller_id);
        $billing = app(BillingService::class);
        $subscription = $billing->subscribe(Plan::factory()->monthly(99_00)->create(['reseller_id' => $reseller->id]), BillingCycle::Monthly, $this->tenant);
        $invoice = Invoice::query()->where('subscription_id', $subscription->id)->sole();

        $resellerAdmin = $this->resellerUser($reseller, ['billing.view', 'billing.manage']);
        $this->actingAs($resellerAdmin, 'sanctum');
        $this->putJson('/api/v1/payments/account', ['environment' => 'sandbox', 'access_token' => 'TEST-REV', 'webhook_secret' => self::SECRET, 'methods' => ['pix'],
            'boleto_days' => 3, 'pix_minutes' => 60, 'financial_account_id' => $this->bank->id])->assertStatus(422); // revendedor não tem conta financeira
        $this->putJson('/api/v1/payments/account', ['environment' => 'sandbox', 'access_token' => 'TEST-REV', 'webhook_secret' => self::SECRET, 'methods' => ['pix'],
            'boleto_days' => 3, 'pix_minutes' => 60])->assertOk();
        $pix = $this->postJson('/api/v1/payments/charges/invoice', ['invoice_id' => $invoice->id, 'method' => 'pix'])->assertCreated()->json('data');
        $this->assertSame(99_00, $pix['amount_cents']);

        // A empresa (cliente) vê a cobrança da fatura dela para pagar; não gera nem cancela.
        $this->actingAs($this->tenantUser($this->tenant, ['billing.view']), 'sanctum');
        $this->getJson("/api/v1/payments/charges?payable_type=invoice&payable_id={$invoice->id}")->assertOk()->assertJsonPath('data.0.pix_code', $pix['pix_code']);
        $this->postJson("/api/v1/payments/charges/{$pix['id']}/cancel")->assertForbidden();

        $this->payments->pay($pix['id']);
        $this->travel(3)->minutes();
        $this->artisan('erp:payments:sync')->assertSuccessful();
        $this->assertSame(['paid', 'pix'], [$invoice->fresh()->status, $invoice->fresh()->payment_method]);
        $this->assertNull($invoice->fresh()->paid_by);
    }
}
