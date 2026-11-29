<?php

namespace Tests\Feature\Pos;

use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\Title;
use App\Modules\Fiscal\Models\FiscalDocument;
use App\Modules\MasterData\Models\PaymentMethod;
use App\Modules\MasterData\Models\Person;
use App\Modules\MasterData\Models\Product;
use App\Modules\Trade\Models\SalesOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Fiscal\FiscalTestCase;

/** Venda no PDV: pagamentos com troco, caixa, recebíveis, estoque, NFC-e, CPF na nota e etiqueta de balança. */
class PosSaleTest extends FiscalTestCase
{
    private PaymentMethod $cash;

    private PaymentMethod $pix;

    private string $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant->forceFill(['modules' => ['estoque', 'fiscal', 'financeiro', 'pdv'], 'tax_id' => '11222333000181', 'legal_name' => 'Padaria Sol Ltda'])->save();
        DB::table('ibge_municipalities')->insert(['code' => '5208707', 'name' => 'Goiânia', 'uf' => 'GO']);
        $this->branch->forceFill(['cnpj' => '11222333000181', 'state_registration' => '109876547', 'city_ibge' => '5208707',
            'address' => ['street' => 'Rua 1', 'number' => '100', 'district' => 'Centro', 'zip' => '74000000']])->save();
        $this->bolo->forceFill(['ncm' => '19059090'])->save();
        $this->regime('simples', ['simples_annexes' => ['I']]);
        // Formas padrão que toda empresa já recebe ao ser criada.
        $this->cash = PaymentMethod::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('type', 'cash')->firstOrFail();
        $this->pix = PaymentMethod::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('type', 'pix')->firstOrFail();
        $this->user = $this->tenantUser($this->tenant, ['pos.sell', 'cash.operate', 'stock.view', 'stock.manage', 'fiscal.manage', 'finance.view']);
        $this->actingAs($this->user, 'sanctum');
        $this->putStock($this->pao, '10');
        $this->putStock($this->bolo, '10');
        $cashAccount = FinancialAccount::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('type', 'cash')->sole();
        $this->session = $this->postJson('/api/v1/finance/cash-sessions', ['account_id' => $cashAccount->id])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/fiscal/emitters/{$this->branch->id}/test-certificate")->assertOk();
        $this->putJson("/api/v1/fiscal/emitters/{$this->branch->id}", ['nfe_series' => 1, 'nfe_next_number' => 1, 'nfce_series' => 1, 'nfce_next_number' => 1, 'csc_id' => '1', 'csc_token' => 'TESTE-CSC-0123456789ABCDEF'])->assertOk();
    }

    /** Pão 2 kg × 15,90 = 31,80 + bolo 30,00 = 61,80. */
    private function sell(array $payments, array $extra = []): TestResponse
    {
        return $this->postJson('/api/v1/pos/sales', $extra + [
            'branch_id' => $this->branch->id, 'cash_session_id' => $this->session,
            'items' => [['product_id' => $this->pao->id, 'quantity' => '2'], ['product_id' => $this->bolo->id, 'quantity' => '1']],
            'payments' => $payments,
        ]);
    }

    public function test_venda_com_pix_e_dinheiro_da_troco_entra_no_caixa_e_emite_nfce(): void
    {
        $response = $this->sell([['payment_method_id' => $this->pix->id, 'amount_cents' => 4000], ['payment_method_id' => $this->cash->id, 'amount_cents' => 3000]])
            ->assertCreated()
            ->assertJsonPath('data.total_cents', 6180)
            ->assertJsonPath('data.change_cents', 820)
            ->assertJsonPath('data.payments.1.change_cents', 820)
            ->assertJsonPath('data.customer.name', 'CONSUMIDOR FINAL')
            ->assertJsonPath('data.document.model', 65)
            ->assertJsonPath('data.document.status', 'authorized')
            ->assertJsonPath('data.document_error', null);

        $order = SalesOrder::withoutGlobalScopes()->findOrFail($response->json('data.id'));
        $this->assertSame(['pos', 'invoiced'], [$order->channel, $order->status]);
        // Dinheiro: 30,00 − troco 8,20 = 21,80 baixado no caixa; Pix: 40,00 a receber (conciliação).
        $titles = Title::withoutGlobalScopes()->where('document_id', $order->id)->orderBy('amount_cents')->get(['amount_cents', 'status'])->toArray();
        $this->assertSame([['amount_cents' => 2180, 'status' => 'paid'], ['amount_cents' => 4000, 'status' => 'open']], $titles);
        $this->assertSame(2180, (int) DB::table('financial_entries')->where('cash_session_id', $this->session)->where('direction', 'in')->sum('amount_cents'));
        $this->assertSame(['8.000', '0.000'], $this->stockOf($this->pao));
        $this->assertStringContainsString('<qrCode>', FiscalDocument::query()->sole()->xml);
    }

    public function test_pagamento_insuficiente_ou_troco_sem_dinheiro_nao_registra_nada(): void
    {
        $this->sell([['payment_method_id' => $this->cash->id, 'amount_cents' => 6000]])
            ->assertStatus(422)->assertJsonValidationErrors(['payments' => 'Faltam R$ 1,80 para completar o pagamento de R$ 61,80.'], 'error.details');
        $this->sell([['payment_method_id' => $this->pix->id, 'amount_cents' => 7000]])
            ->assertStatus(422)->assertJsonValidationErrors(['payments' => 'Troco só em dinheiro: o valor em cartão/Pix passa do total da venda.'], 'error.details');

        $this->assertSame(0, SalesOrder::withoutGlobalScopes()->where('channel', 'pos')->count());
        $this->assertSame(['10.000', '0.000'], $this->stockOf($this->pao));
    }

    public function test_sem_caixa_aberto_nao_vende(): void
    {
        $this->sell([['payment_method_id' => $this->cash->id, 'amount_cents' => 6180]], ['cash_session_id' => null])
            ->assertStatus(422)->assertJsonValidationErrors(['cash_session_id' => 'Abra o caixa antes de vender.'], 'error.details');
    }

    public function test_cpf_na_nota_cria_o_cliente_uma_vez(): void
    {
        $pay = [['payment_method_id' => $this->cash->id, 'amount_cents' => 6180]];
        $this->sell($pay, ['customer_document' => '529.982.247-25', 'customer_name' => 'Maria'])->assertCreated()->assertJsonPath('data.customer.document', '52998224725');
        $this->sell($pay, ['customer_document' => '52998224725'])->assertCreated()->assertJsonPath('data.customer.name', 'Maria');

        $this->assertSame(1, Person::withoutGlobalScopes()->where('document', '52998224725')->count());
        $this->sell($pay, ['customer_document' => '111.111.111-11'])->assertStatus(422)->assertJsonValidationErrors(['customer_document'], 'error.details');
    }

    public function test_falha_da_nfce_nao_desfaz_a_venda(): void
    {
        DB::table('fiscal_emitters')->update(['certificate_pfx' => null]);

        $response = $this->sell([['payment_method_id' => $this->cash->id, 'amount_cents' => 6180]])->assertCreated()
            ->assertJsonPath('data.document', null)
            ->assertJsonPath('data.document_error', 'A filial Matriz não tem certificado digital A1 cadastrado.');
        $this->assertSame('invoiced', SalesOrder::withoutGlobalScopes()->find($response->json('data.id'))->status);
    }

    public function test_etiqueta_de_balanca_com_preco_fecha_o_valor_da_etiqueta(): void
    {
        $queijo = Product::factory()->create(['tenant_id' => $this->tenant->id, 'code' => '1234', 'name' => 'Queijo minas', 'unit_id' => $this->pao->unit_id, 'price_cents' => 4990, 'ncm' => '04069010']);
        $label = $this->ean('201234001001'); // R$ 10,01 de queijo a R$ 49,90/kg → 0,2006 kg → 0,201 kg

        $line = $this->getJson('/api/v1/pos/lookup?q='.$label)->assertOk()->assertJsonPath('data.0.product_id', $queijo->id)->json('data.0');
        $this->assertSame(['0.201', 1001], [$line['quantity'], $line['label_price_cents']]);
        $this->assertSame(1001, (int) round(0.201 * 4990) - $line['discount_cents']);

        $this->getJson('/api/v1/pos/lookup?q=bolo')->assertOk()->assertJsonPath('data.0.name', 'Bolo');
        $this->getJson('/api/v1/pos/lookup?q=PAO')->assertOk()->assertJsonPath('data.0.unit_price_cents', 1590);
    }

    public function test_tela_inicial_traz_caixa_formas_e_se_a_filial_emite_nfce(): void
    {
        $response = $this->getJson('/api/v1/pos/bootstrap')->assertOk()
            ->assertJsonPath('data.requires_cash_session', true)
            ->assertJsonPath('data.cash_sessions.0.id', $this->session)
            ->assertJsonFragment(['id' => $this->pix->id, 'name' => 'Pix', 'type' => 'pix']);
        $readiness = collect($response->json('data.branches'))->pluck('nfce_ready', 'id');
        $this->assertTrue($readiness[$this->branch->id]);   // certificado + CSC
        $this->assertFalse($readiness[$this->branch2->id]); // sem emissor configurado
    }

    public function test_acesso_exige_modulo_pdv_e_permissao(): void
    {
        $this->actingAs($this->tenantUser($this->tenant, ['sales.view']), 'sanctum');
        $this->getJson('/api/v1/pos/bootstrap')->assertForbidden();

        $this->actingAs($this->user, 'sanctum');
        $this->tenant->forceFill(['modules' => ['estoque', 'fiscal', 'financeiro']])->save();
        $this->getJson('/api/v1/pos/bootstrap')->assertForbidden();
    }

    private function ean(string $twelve): string
    {
        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $sum += (int) $twelve[$i] * ($i % 2 === 0 ? 1 : 3);
        }

        return $twelve.((10 - $sum % 10) % 10);
    }
}
