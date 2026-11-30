<?php

namespace Tests\Feature\Pos;

use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\Title;
use App\Modules\MasterData\Models\PaymentMethod;
use App\Modules\Payments\Models\PaymentCharge;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Fiscal\FiscalTestCase;

/**
 * Pix com QR e maquininha Point no PDV (10B), com o Mercado Pago simulado: a cobrança é gerada antes da venda,
 * a tela consulta até o pagamento cair e a venda usa a cobrança paga (título já baixado na conta do Mercado Pago).
 * Venda padrão: pão 2 kg × 15,90 + bolo 30,00 = 61,80.
 */
class PosOnlinePaymentTest extends FiscalTestCase
{
    private PaymentMethod $pix;

    private PaymentMethod $credit;

    private FinancialAccount $mercadoPago;

    private string $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant->forceFill(['modules' => ['estoque', 'financeiro', 'pdv', 'pagamentos']])->save();
        $this->pix = PaymentMethod::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('type', 'pix')->firstOrFail();
        $this->credit = PaymentMethod::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('type', 'credit_card')->firstOrFail();
        $this->user = $this->tenantUser($this->tenant, ['pos.sell', 'cash.operate', 'stock.view', 'stock.manage', 'finance.view', 'finance.manage']);
        $this->actingAs($this->user, 'sanctum');
        $this->putStock($this->pao, '10');
        $this->putStock($this->bolo, '10');
        $this->mercadoPago = FinancialAccount::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'type' => 'bank', 'name' => 'Mercado Pago', 'opening_date' => now()->toDateString()]);
        $cash = FinancialAccount::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('type', 'cash')->sole();
        $this->session = $this->postJson('/api/v1/finance/cash-sessions', ['account_id' => $cash->id])->assertCreated()->json('data.id');
        $this->putJson('/api/v1/payments/account', ['environment' => 'sandbox', 'access_token' => 'TEST-PDV', 'financial_account_id' => $this->mercadoPago->id,
            'methods' => ['pix'], 'boleto_days' => 3, 'pix_minutes' => 30])->assertOk();
    }

    private function sell(array $payments): TestResponse
    {
        return $this->postJson('/api/v1/pos/sales', ['branch_id' => $this->branch->id, 'cash_session_id' => $this->session, 'document' => 'none',
            'items' => [['product_id' => $this->pao->id, 'quantity' => '2'], ['product_id' => $this->bolo->id, 'quantity' => '1']], 'payments' => $payments]);
    }

    public function test_pix_com_qr_pago_finaliza_a_venda_com_o_titulo_ja_baixado(): void
    {
        $this->getJson('/api/v1/pos/bootstrap')->assertOk()->assertJsonPath('data.online_payments.pix', true)
            ->assertJsonPath('data.company.legal_name', $this->tenant->legal_name)->assertJsonPath('data.branches.0.cnpj', $this->branch->cnpj); // cabeçalho do cupom (SEUPOS)
        $pix = $this->postJson('/api/v1/pos/charges', ['branch_id' => $this->branch->id, 'method' => 'pix', 'amount_cents' => 61_80])->assertCreated()->json('data');
        $this->assertStringStartsWith('000201', $pix['pix_code']);
        $this->assertSame('pos', $pix['payable_type']);

        // Ainda não pago: a venda recusa a cobrança.
        $this->sell([['payment_method_id' => $this->pix->id, 'amount_cents' => 61_80, 'charge_id' => $pix['id']]])->assertStatus(422)
            ->assertJsonValidationErrors(['payments.0.charge_id'], 'error.details');
        $this->postJson("/api/v1/pos/charges/{$pix['id']}/refresh")->assertOk()->assertJsonPath('data.status', 'pending');

        $this->payments->pay($pix['id']);
        $this->postJson("/api/v1/pos/charges/{$pix['id']}/refresh")->assertOk()->assertJsonPath('data.status', 'paid');
        $sale = $this->sell([['payment_method_id' => $this->pix->id, 'amount_cents' => 61_80, 'charge_id' => $pix['id']]])->assertCreated()->json('data');

        $title = Title::withoutGlobalScopes()->where('document_id', $sale['id'])->sole();
        $this->assertSame(['paid', 61_80], [$title->status, $title->paid_cents]);
        $this->assertSame(61_80, $this->mercadoPago->fresh()->balance());
        $charge = PaymentCharge::query()->findOrFail($pix['id']);
        $this->assertSame(['title', $title->id], [$charge->payable_type, $charge->payable_id]);
        $this->assertNotNull($charge->settlement_id);
        // A mesma cobrança não paga outra venda.
        $this->sell([['payment_method_id' => $this->pix->id, 'amount_cents' => 61_80, 'charge_id' => $pix['id']]])->assertStatus(422);
    }

    public function test_cartao_na_maquininha_da_filial_e_cliente_que_desiste_cancela(): void
    {
        $this->postJson('/api/v1/pos/charges', ['branch_id' => $this->branch->id, 'method' => 'point', 'amount_cents' => 61_80])->assertStatus(422);
        $devices = $this->getJson('/api/v1/payments/terminals')->assertOk()->json('data.devices');
        $this->assertSame('PAX_A910__SMARTPOS1', $devices[0]['id']);
        $terminal = $this->postJson('/api/v1/payments/terminals', ['device_id' => $devices[0]['id'], 'branch_id' => $this->branch->id, 'name' => 'Caixa 1'])->assertCreated()->json('data');
        $this->getJson('/api/v1/pos/bootstrap')->assertJsonPath('data.online_payments.terminals.0.name', 'Caixa 1');

        // Cliente desiste: cancela a cobrança na maquininha.
        $first = $this->postJson('/api/v1/pos/charges', ['branch_id' => $this->branch->id, 'method' => 'point', 'amount_cents' => 61_80, 'terminal_id' => $terminal['id']])->assertCreated()->json('data');
        $this->postJson("/api/v1/pos/charges/{$first['id']}/cancel")->assertOk()->assertJsonPath('data.status', 'canceled');
        $this->assertSame('CANCELED', $this->payments->intents[$first['provider_id']]['state']);

        $card = $this->postJson('/api/v1/pos/charges', ['branch_id' => $this->branch->id, 'method' => 'point', 'amount_cents' => 61_80, 'terminal_id' => $terminal['id'],
            'card_type' => 'credit_card', 'installments' => 2])->assertCreated()->json('data');
        $this->assertSame(['credit_card', 61_80], [$this->payments->intents[$card['provider_id']]['type'], $this->payments->intents[$card['provider_id']]['amount_cents']]);
        $this->payments->swipe($card['provider_id']);
        $this->postJson("/api/v1/pos/charges/{$card['id']}/refresh")->assertOk()->assertJsonPath('data.status', 'paid');

        // Pix não serve para a cobrança da maquininha; cartão de crédito sim.
        $this->sell([['payment_method_id' => $this->pix->id, 'amount_cents' => 61_80, 'charge_id' => $card['id']]])->assertStatus(422)
            ->assertJsonValidationErrors(['payments.0.charge_id' => 'O pagamento online não confere com a forma ou o valor lançado.'], 'error.details');
        $sale = $this->sell([['payment_method_id' => $this->credit->id, 'amount_cents' => 61_80, 'charge_id' => $card['id']]])->assertCreated()->json('data');
        $this->assertSame('paid', Title::withoutGlobalScopes()->where('document_id', $sale['id'])->sole()->status);
    }

    public function test_cartao_recusado_na_maquininha_fica_recusado_e_sem_modulo_nao_cobra(): void
    {
        $terminal = $this->postJson('/api/v1/payments/terminals', ['device_id' => 'PAX_A910__SMARTPOS1', 'branch_id' => $this->branch->id, 'name' => 'Caixa 1'])->assertCreated()->json('data');
        $card = $this->postJson('/api/v1/pos/charges', ['branch_id' => $this->branch->id, 'method' => 'point', 'amount_cents' => 61_80, 'terminal_id' => $terminal['id']])->json('data');
        $this->payments->swipe($card['provider_id'], 'rejected');
        $this->postJson("/api/v1/pos/charges/{$card['id']}/refresh")->assertOk()->assertJsonPath('data.status', 'failed');

        $this->tenant->forceFill(['modules' => ['estoque', 'financeiro', 'pdv']])->save();
        $this->getJson('/api/v1/pos/bootstrap')->assertJsonPath('data.online_payments.pix', false);
        $this->postJson('/api/v1/pos/charges', ['branch_id' => $this->branch->id, 'method' => 'pix', 'amount_cents' => 100])->assertForbidden();
    }
}
