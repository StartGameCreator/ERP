<?php

namespace Tests\Feature\Fiscal;

use App\Modules\Finance\Models\Title;
use App\Modules\Fiscal\Models\FiscalDocument;
use App\Modules\Fiscal\Models\FiscalRule;
use App\Modules\MasterData\Models\Person;
use App\Modules\MasterData\Models\Product;
use Illuminate\Support\Facades\DB;

/**
 * ISS, retenções e NFS-e nacional (9.4C). Prestador no Lucro Presumido em Goiânia; serviço de consultoria (LC 116
 * 17.01, cTribNac 170101) de R$ 1.000,00 para tomador PJ, com retenção de PIS/COFINS/CSLL e IRRF 1,5%.
 * ISS 5% = 50,00 (não retido) · PIS 0,65% = 6,50 · COFINS 3% = 30,00 · retenções: PIS 6,50 + COFINS 30,00 + CSLL 10,00 + IRRF 15,00 = 61,50.
 */
class IssNfseTest extends FiscalTestCase
{
    private Person $company;

    private Product $consulting;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant->forceFill(['modules' => ['estoque', 'fiscal', 'financeiro'], 'tax_id' => '11222333000181', 'legal_name' => 'Consultoria Sol Ltda'])->save();
        DB::table('ibge_municipalities')->insert([['code' => '5208707', 'name' => 'Goiânia', 'uf' => 'GO'], ['code' => '5201108', 'name' => 'Anápolis', 'uf' => 'GO']]);
        $this->branch->forceFill(['cnpj' => '11222333000181', 'state_registration' => '109876547', 'municipal_registration' => '123456', 'city_ibge' => '5208707',
            'address' => ['street' => 'Rua 1', 'number' => '100', 'district' => 'Centro', 'zip' => '74000000']])->save();
        $this->company = Person::factory()->create(['tenant_id' => $this->tenant->id, 'kind' => 'company', 'name' => 'Indústria Anápolis Ltda', 'document' => '11444777000161',
            'roles' => ['customer'], 'state' => 'GO', 'city_ibge' => '5201108', 'ie_indicator' => 1, 'state_registration' => '109876547',
            'street' => 'Av. Brasil', 'number' => '50', 'district' => 'Jundiaí', 'zip' => '75000000', 'email' => 'fiscal@industria.example']);
        $this->consulting = Product::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'service', 'code' => 'CONS', 'name' => 'Consultoria tributária',
            'unit_id' => $this->bolo->unit_id, 'price_cents' => 100000, 'service_code' => '17.01', 'national_tax_code' => '170101',
            'federal_retentions' => ['pis_cofins_csll', 'irrf_1_5']]);
        $this->bolo->forceFill(['ncm' => '19059090'])->save();
        $this->user = $this->tenantUser($this->tenant, ['sales.view', 'sales.manage', 'stock.view', 'stock.manage', 'fiscal.view', 'fiscal.manage', 'fiscal.issue', 'finance.view', 'products.manage']);
        $this->actingAs($this->user, 'sanctum');
        $this->regime('presumido');
        $this->putStock($this->bolo, '10');
        $this->postJson("/api/v1/fiscal/emitters/{$this->branch->id}/test-certificate")->assertOk();
    }

    /** @param  list<array{0: Product, 1: string}>  $items */
    private function invoiced(array $items, ?Person $customer = null): string
    {
        $id = $this->postJson('/api/v1/sales-orders', ['type' => 'order', 'branch_id' => $this->branch->id, 'customer_id' => ($customer ?? $this->company)->id,
            'items' => array_map(fn ($i) => ['product_id' => $i[0]->id, 'quantity' => $i[1]], $items)])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/sales-orders/{$id}/confirm")->assertOk();
        $this->postJson("/api/v1/sales-orders/{$id}/invoice")->assertOk();

        return $id;
    }

    private function taxes(string $orderId): array
    {
        return DB::table('document_taxes')->where('document_id', $orderId)->pluck('amount_cents', 'tax')->map(fn ($v) => (int) $v)->all();
    }

    public function test_iss_e_retencoes_federais_e_titulo_pelo_valor_liquido(): void
    {
        $id = $this->invoiced([[$this->consulting, '1']]);

        $taxes = $this->taxes($id);
        $this->assertSame([50_00, 6_50, 30_00, 6_50, 30_00, 10_00, 15_00],
            [$taxes['iss'], $taxes['pis'], $taxes['cofins'], $taxes['ret_pis'], $taxes['ret_cofins'], $taxes['ret_csll'], $taxes['ret_irrf']]);
        $this->assertArrayNotHasKey('icms', $taxes);
        $order = $this->getJson("/api/v1/sales-orders/{$id}")->assertOk();
        $this->assertSame([1000_00, 61_50], [$order->json('data.total_cents'), $order->json('data.fiscal.withheld_cents')]);
        // O tomador paga 938,50; os 61,50 retidos ele recolhe em nome do prestador.
        $this->assertSame(1000_00 - 61_50, (int) Title::query()->where('document_id', $id)->sum('amount_cents'));
    }

    public function test_retencoes_de_ate_dez_reais_sao_dispensadas_e_pessoa_fisica_nao_retem(): void
    {
        $this->consulting->forceFill(['price_cents' => 100_00])->save(); // PCC 4,65 e IRRF 1,50
        $taxes = $this->taxes($this->invoiced([[$this->consulting, '1']]));
        $this->assertSame([0, 0, 0, 0], [$taxes['ret_pis'], $taxes['ret_cofins'], $taxes['ret_csll'], $taxes['ret_irrf']]);

        $person = Person::factory()->create(['tenant_id' => $this->tenant->id, 'kind' => 'individual', 'name' => 'Ana', 'document' => '52998224725', 'roles' => ['customer'], 'state' => 'GO', 'ie_indicator' => 9]);
        $taxes = $this->taxes($this->invoiced([[$this->consulting, '20']], $person));
        $this->assertArrayNotHasKey('ret_irrf', $taxes);
        $this->assertSame(100_00, $taxes['iss']);
    }

    public function test_iss_retido_pelo_tomador_por_regra_da_empresa(): void
    {
        $this->companyRule('iss', ['name' => 'ISS consultoria retido por PJ (lei municipal)', 'municipality' => '5208707', 'service_code' => '17.01',
            'result' => ['rate' => '3.00', 'taxation' => '1', 'withholding' => 'company_customer']]);
        $id = $this->invoiced([[$this->consulting, '1']]);
        $iss = DB::table('document_taxes')->where('document_id', $id)->where('tax', 'iss')->first();
        $this->assertSame([30_00, true], [(int) $iss->amount_cents, json_decode($iss->details, true)['withheld']]);
        $this->assertSame(61_50 + 30_00, $this->getJson("/api/v1/sales-orders/{$id}")->json('data.fiscal.withheld_cents'));

        $dps = $this->postJson('/api/v1/fiscal/documents', ['sales_order_id' => $id, 'model' => 99])->assertCreated();
        $this->assertStringContainsString('<tpRetISSQN>2</tpRetISSQN>', FiscalDocument::query()->findOrFail($dps->json('data.0.id'))->xml);
    }

    public function test_pedido_com_mercadoria_e_servico_gera_nfe_so_das_mercadorias_e_nfse_do_servico(): void
    {
        $id = $this->invoiced([[$this->bolo, '1'], [$this->consulting, '1']]);

        $nfe = $this->postJson('/api/v1/fiscal/documents', ['sales_order_id' => $id, 'model' => 55])->assertCreated()->json('data');
        $this->assertSame([30_00, 'authorized'], [$nfe['total_cents'], $nfe['status']]);
        $this->assertStringNotContainsString('Consultoria tributária', FiscalDocument::query()->findOrFail($nfe['id'])->xml);

        $nfse = $this->postJson('/api/v1/fiscal/documents', ['sales_order_id' => $id, 'model' => 99])->assertCreated()->json('data');
        $this->assertCount(1, $nfse);
        $this->assertSame(['authorized', 99, 1000_00, '1'], [$nfse[0]['status'], $nfse[0]['model'], $nfse[0]['total_cents'], $nfse[0]['protocol']]);
        $this->assertSame(50, strlen($nfse[0]['access_key']));
        $dps = $this->nfse->received[0];
        foreach (['<cTribNac>170101</cTribNac>', '<vServ>1000.00</vServ>', '<opSimpNac>1</opSimpNac>', '<tpRetISSQN>1</tpRetISSQN>', '<CNPJ>11444777000161</CNPJ>',
            '<cLocPrestacao>5208707</cLocPrestacao>', '<tpRetPisCofins>1</tpRetPisCofins>', '<vRetIRRF>15.00</vRetIRRF>', '<vRetCSLL>10.00</vRetCSLL>', '<Signature'] as $fragment) {
            $this->assertStringContainsString($fragment, $dps);
        }
        $this->assertMatchesRegularExpression('/Id="DPS520870721122233300018100001000000000000001"/', $dps);
        $this->postJson('/api/v1/fiscal/documents', ['sales_order_id' => $id, 'model' => 99])->assertStatus(422);
        $this->get("/api/v1/fiscal/documents/{$nfse[0]['id']}/danfe")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('<nNFSe>1</nNFSe>', FiscalDocument::query()->findOrFail($nfse[0]['id'])->authorized_xml);
    }

    public function test_servicos_com_codigos_diferentes_geram_uma_nfse_cada(): void
    {
        $training = Product::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'service', 'code' => 'TREIN', 'name' => 'Treinamento',
            'unit_id' => $this->bolo->unit_id, 'price_cents' => 50000, 'service_code' => '08.02', 'national_tax_code' => '080201']);
        $id = $this->invoiced([[$this->consulting, '1'], [$training, '1']]);

        $docs = $this->postJson('/api/v1/fiscal/documents', ['sales_order_id' => $id, 'model' => 99])->assertCreated()->json('data');
        $this->assertSame([[1, 1000_00], [2, 500_00]], array_map(fn ($d) => [$d['number'], $d['total_cents']], $docs));
        $this->postJson('/api/v1/fiscal/documents', ['sales_order_id' => $id, 'model' => 55])->assertStatus(422)
            ->assertJsonValidationErrors(['model' => 'Este pedido só tem serviços: emita a NFS-e.'], 'error.details');
    }

    public function test_sem_resposta_a_dps_fica_assinada_e_o_agendador_envia_recusa_fica_rejeitada(): void
    {
        $this->nfse->send = ['unavailable'];
        $id = $this->invoiced([[$this->consulting, '1']]);
        $doc = $this->postJson('/api/v1/fiscal/documents', ['sales_order_id' => $id, 'model' => 99])->assertCreated()->json('data.0');
        $this->assertSame(['signed', 1], [$doc['status'], $doc['attempts']]);
        $this->travel(3)->minutes();
        $this->artisan('erp:fiscal:transmit')->assertSuccessful();
        $this->assertSame('authorized', FiscalDocument::query()->findOrFail($doc['id'])->status);

        $this->nfse->send = ['rejected'];
        $other = $this->postJson('/api/v1/fiscal/documents', ['sales_order_id' => $this->invoiced([[$this->consulting, '1']]), 'model' => 99])->assertCreated()->json('data.0');
        $this->assertSame(['rejected', 'E0312 – Codigo de tributacao nacional inexistente'], [$other['status'], $other['status_message']]);
    }

    public function test_cancelamento_da_nfse_com_motivo(): void
    {
        $doc = $this->postJson('/api/v1/fiscal/documents', ['sales_order_id' => $this->invoiced([[$this->consulting, '1']]), 'model' => 99])->json('data.0');

        $this->nfse->eventStatus = 400;
        $this->postJson("/api/v1/fiscal/documents/{$doc['id']}/cancel", ['reason' => '2', 'justification' => 'Servico nao foi prestado ao cliente'])->assertStatus(422);
        $this->nfse->eventStatus = 201;
        $this->postJson("/api/v1/fiscal/documents/{$doc['id']}/cancel", ['reason' => '2', 'justification' => 'Servico nao foi prestado ao cliente'])->assertOk()
            ->assertJsonPath('data.status', 'canceled');
        $event = end($this->nfse->events);
        $this->assertStringContainsString("<chNFSe>{$doc['access_key']}</chNFSe>", $event);
        $this->assertStringContainsString('<cMotivo>2</cMotivo>', $event);
        $this->assertStringContainsString('<Signature', $event);
    }

    public function test_apuracao_do_iss_no_presumido_desconta_o_retido(): void
    {
        $this->travelTo('2026-10-15 10:00:00');
        $this->invoiced([[$this->consulting, '1']]);
        $this->companyRule('iss', ['name' => 'ISS retido', 'municipality' => '5208707', 'product_id' => $this->consulting->id,
            'result' => ['rate' => '5.00', 'taxation' => '1', 'withholding' => 'always'], 'valid_from' => '2026-10-20']);
        $this->travelTo('2026-10-25 10:00:00');
        $this->invoiced([[$this->consulting, '1']]);
        $this->travelTo('2026-11-28 10:00:00');

        $iss = collect($this->getJson('/api/v1/fiscal/assessments?period=2026-10')->assertOk()->json('data.assessments'))->firstWhere('kind', 'iss');
        $this->assertSame([50_00, 50_00, '2026-11-10'], [$iss['amount_cents'], $iss['details']['withheld_cents'], $iss['due_date']]);
        $this->assertSame([['ISS-5208707', 'ISS Goiânia', 50_00]], array_map(fn ($g) => [$g['code'], $g['label'], $g['amount_cents']], $iss['guides']));
    }

    public function test_simples_iss_no_das_sem_retencoes_federais_e_cadastro_validado(): void
    {
        $this->regime('simples', ['simples_annexes' => ['III'], 'valid_from' => '2026-11-01']);
        $taxes = $this->taxes($this->invoiced([[$this->consulting, '1']]));
        $this->assertSame(0, $taxes['iss']);
        $this->assertArrayNotHasKey('ret_irrf', $taxes);

        $this->postJson('/api/v1/products', ['type' => 'product', 'code' => 'X1', 'name' => 'Item', 'unit_id' => $this->bolo->unit_id, 'price_cents' => 100, 'service_code' => '17.01'])
            ->assertStatus(422)->assertJsonValidationErrors(['service_code'], 'error.details');
        $this->postJson('/api/v1/products', ['type' => 'service', 'code' => 'S2', 'name' => 'Serviço', 'unit_id' => $this->bolo->unit_id, 'price_cents' => 100,
            'service_code' => '17.01', 'federal_retentions' => ['irrf_1', 'irrf_1_5']])->assertStatus(422)->assertJsonValidationErrors(['federal_retentions'], 'error.details');
        $this->assertTrue(FiscalRule::withoutGlobalScopes()->where('tax', 'iss')->whereNull('tenant_id')->where('municipality', '5300108')->exists());
    }
}
