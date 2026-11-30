<?php

namespace Tests\Feature\Fiscal;

use App\Modules\Fiscal\Models\FiscalDocument;
use App\Modules\Fiscal\Models\FiscalEmitter;
use App\Modules\Fiscal\Services\EmitterService;
use App\Modules\MasterData\Models\Person;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use NFePHP\Common\Keys;

/**
 * Emissão em homologação (SEFAZ simulada; o envio está no SefazTransmissionTest): número, XML 4.00 com CBS/IBS, assinatura com certificado de teste,
 * validação no XSD oficial, chave de acesso, DANFE/DANFCE e as recusas que não podem consumir número.
 */
class DocumentIssueTest extends FiscalTestCase
{
    private Person $buyer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant->forceFill(['modules' => ['estoque', 'fiscal'], 'tax_id' => '11222333000181', 'legal_name' => 'Padaria Sol Ltda'])->save();
        DB::table('ibge_municipalities')->insert([['code' => '5208707', 'name' => 'Goiânia', 'uf' => 'GO'], ['code' => '5201108', 'name' => 'Anápolis', 'uf' => 'GO']]);
        $this->branch->forceFill(['cnpj' => '11222333000181', 'state_registration' => '109876547', 'city_ibge' => '5208707',
            'address' => ['street' => 'Rua 1', 'number' => '100', 'district' => 'Centro', 'zip' => '74000000', 'city' => 'Goiânia', 'state' => 'GO']])->save();
        $this->buyer = Person::factory()->create(['tenant_id' => $this->tenant->id, 'kind' => 'company', 'name' => 'Mercado Anápolis Ltda', 'document' => '11444777000161',
            'roles' => ['customer'], 'state' => 'GO', 'city_ibge' => '5201108', 'ie_indicator' => 1, 'state_registration' => '109876547',
            'street' => 'Av. Brasil', 'number' => '50', 'district' => 'Jundiaí', 'zip' => '75000000']);
        $this->bolo->forceFill(['ncm' => '19059090'])->save();
        $this->user = $this->tenantUser($this->tenant, ['sales.view', 'sales.manage', 'stock.view', 'stock.manage', 'fiscal.view', 'fiscal.manage', 'fiscal.issue']);
        $this->actingAs($this->user, 'sanctum');
        $this->regime('real', ['irpj_period' => 'quarterly']);
        $this->putStock($this->pao, '10');
        $this->putStock($this->bolo, '10');
    }

    private function invoicedOrder(?Person $customer = null): string
    {
        $id = $this->postJson('/api/v1/sales-orders', ['type' => 'order', 'branch_id' => $this->branch->id, 'customer_id' => ($customer ?? $this->buyer)->id,
            'items' => [['product_id' => $this->pao->id, 'quantity' => '2'], ['product_id' => $this->bolo->id, 'quantity' => '1']], 'discount_cents' => 100])
            ->assertCreated()->json('data.id');
        $this->postJson("/api/v1/sales-orders/{$id}/confirm")->assertOk();
        $this->postJson("/api/v1/sales-orders/{$id}/invoice")->assertOk();

        return $id;
    }

    private function installTestCertificate(): void
    {
        $this->postJson("/api/v1/fiscal/emitters/{$this->branch->id}/test-certificate")->assertOk()
            ->assertJsonPath('data.certificate.cnpj', '11222333000181')->assertJsonMissingPath('data.certificate_pfx');
    }

    public function test_nfe_assinada_e_valida_no_schema_com_chave_e_totais_do_pedido(): void
    {
        $this->installTestCertificate();
        $orderId = $this->invoicedOrder();

        $response = $this->postJson('/api/v1/fiscal/documents', ['sales_order_id' => $orderId, 'model' => 55])->assertCreated()
            ->assertJsonPath('data.status', 'authorized')->assertJsonPath('data.number', 1)->assertJsonPath('data.series', 1)
            ->assertJsonPath('data.total_cents', 6180 - 100)->assertJsonMissingPath('data.xml');
        $key = $response->json('data.access_key');
        $this->assertTrue(Keys::isValid($key));
        $this->assertSame('52', substr($key, 0, 2));            // cUF de Goiás
        $this->assertSame('11222333000181', substr($key, 6, 14)); // CNPJ do emitente
        $this->assertSame('55', substr($key, 20, 2));

        $xml = FiscalDocument::query()->findOrFail($response->json('data.id'))->xml;
        $this->assertStringContainsString('<Signature', $xml);
        $this->assertStringContainsString('<xNome>NF-E EMITIDA EM AMBIENTE DE HOMOLOGACAO - SEM VALOR FISCAL</xNome>', $xml);
        $this->assertStringContainsString('<CFOP>5102</CFOP>', $xml);
        $this->assertStringContainsString('<IBSCBS>', $xml);                // grupo da reforma (CBS/IBS 2026)
        $this->assertStringContainsString('<vNF>60.80</vNF>', $xml);
        $this->assertSame(2, FiscalEmitter::query()->sole()->nfe_next_number);

        $this->get("/api/v1/fiscal/documents/{$response->json('data.id')}/xml")->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
        $pdf = $this->get("/api/v1/fiscal/documents/{$response->json('data.id')}/danfe")->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        $this->assertStringStartsWith('%PDF', $pdf);
    }

    public function test_nfce_para_consumidor_nao_identificado_leva_qr_code(): void
    {
        $this->installTestCertificate();
        $this->putJson("/api/v1/fiscal/emitters/{$this->branch->id}", ['nfe_series' => 1, 'nfe_next_number' => 1, 'nfce_series' => 2, 'nfce_next_number' => 10, 'csc_id' => '1', 'csc_token' => 'TESTE-CSC-0123456789ABCDEF'])
            ->assertOk()->assertJsonPath('data.has_csc', true)->assertJsonMissingPath('data.csc_token');
        $consumer = Person::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Consumidor', 'document' => null, 'roles' => ['customer'], 'state' => 'GO', 'ie_indicator' => 9]);

        $id = $this->postJson('/api/v1/fiscal/documents', ['sales_order_id' => $this->invoicedOrder($consumer), 'model' => 65])->assertCreated()
            ->assertJsonPath('data.series', 2)->assertJsonPath('data.number', 10)->json('data.id');

        $xml = FiscalDocument::query()->findOrFail($id)->xml;
        $this->assertStringContainsString('<infNFeSupl><qrCode>', $xml);
        $this->assertStringNotContainsString('<dest>', $xml);
        $this->assertStringStartsWith('%PDF', $this->get("/api/v1/fiscal/documents/{$id}/danfe")->assertOk()->getContent());
    }

    public function test_recusas_nao_consomem_numero(): void
    {
        $orderId = $this->invoicedOrder();
        $this->postJson('/api/v1/fiscal/documents', ['sales_order_id' => $orderId, 'model' => 55])
            ->assertStatus(422)->assertJsonValidationErrors(['certificate' => 'A filial Matriz não tem certificado digital A1 cadastrado.'], 'error.details');

        $this->installTestCertificate();
        $this->postJson('/api/v1/fiscal/documents', ['sales_order_id' => $orderId, 'model' => 65])
            ->assertStatus(422)->assertJsonValidationErrors(['model' => 'NFC-e é só para consumidor final: para contribuinte do ICMS, emita NF-e.'], 'error.details');

        $this->bolo->forceFill(['ncm' => null])->save();
        $this->postJson('/api/v1/fiscal/documents', ['sales_order_id' => $orderId, 'model' => 55])
            ->assertStatus(422)->assertJsonValidationErrors(['document' => 'Informe o NCM do produto Bolo.'], 'error.details');
        $this->assertSame(1, FiscalEmitter::query()->sole()->nfe_next_number);
        $this->assertSame(0, FiscalDocument::query()->count());
    }

    public function test_pedido_nao_faturado_ou_com_nota_nao_emite_de_novo(): void
    {
        $this->installTestCertificate();
        $draft = $this->postJson('/api/v1/sales-orders', ['type' => 'order', 'branch_id' => $this->branch->id, 'customer_id' => $this->buyer->id, 'items' => [['product_id' => $this->pao->id, 'quantity' => '1']]])->json('data.id');
        $this->postJson('/api/v1/fiscal/documents', ['sales_order_id' => $draft, 'model' => 55])
            ->assertStatus(422)->assertJsonValidationErrors(['sales_order_id' => 'A nota é emitida a partir de um pedido faturado com o módulo fiscal.'], 'error.details');

        $orderId = $this->invoicedOrder();
        $this->postJson('/api/v1/fiscal/documents', ['sales_order_id' => $orderId, 'model' => 55])->assertCreated();
        $this->postJson('/api/v1/fiscal/documents', ['sales_order_id' => $orderId, 'model' => 55])
            ->assertStatus(422)->assertJsonValidationErrors(['sales_order_id' => 'Este pedido já tem a nota 1 (Autorizada).'], 'error.details');
    }

    public function test_certificado_e_validado_e_numeracao_nao_volta(): void
    {
        $this->post("/api/v1/fiscal/emitters/{$this->branch->id}/certificate", ['certificate' => UploadedFile::fake()->createWithContent('a1.pfx', 'lixo'), 'password' => 'x'], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors(['certificate' => 'Não foi possível abrir o certificado: confira o arquivo .pfx e a senha.'], 'error.details');
        $other = EmitterService::testCertificate('11444777000161', 'OUTRA EMPRESA');
        $this->post("/api/v1/fiscal/emitters/{$this->branch->id}/certificate", ['certificate' => UploadedFile::fake()->createWithContent('a1.pfx', $other['pfx']), 'password' => $other['password']], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors(['certificate' => 'O certificado é do CNPJ 11444777000161, que não é da empresa desta filial (11222333000181).'], 'error.details');

        $this->installTestCertificate();
        $this->postJson('/api/v1/fiscal/documents', ['sales_order_id' => $this->invoicedOrder(), 'model' => 55])->assertCreated();
        $this->putJson("/api/v1/fiscal/emitters/{$this->branch->id}", ['nfe_series' => 1, 'nfe_next_number' => 1, 'nfce_series' => 1, 'nfce_next_number' => 1])
            ->assertStatus(422)->assertJsonValidationErrors(['nfe_next_number' => 'Já existe a nota 1 nesta série: o próximo número deve ser maior.'], 'error.details');
        // Segredos nunca saem nem vão para a auditoria.
        $audits = DB::table('audit_logs')->where('event', 'like', 'fiscal_emitter.%')->get();
        $this->assertNotEmpty($audits);
        foreach ($audits as $audit) {
            $this->assertEmpty(array_intersect(['certificate_pfx', 'certificate_password', 'csc_token'], array_keys(json_decode((string) $audit->new_values, true) ?? [])));
        }
        $this->assertStringNotContainsString('BEGIN', (string) DB::table('fiscal_emitters')->value('certificate_pfx'));
    }

    public function test_emissao_exige_permissao(): void
    {
        $this->installTestCertificate();
        $orderId = $this->invoicedOrder();
        $this->actingAs($this->tenantUser($this->tenant, ['fiscal.view']), 'sanctum');

        $this->postJson('/api/v1/fiscal/documents', ['sales_order_id' => $orderId, 'model' => 55])->assertForbidden();
        $this->postJson("/api/v1/fiscal/emitters/{$this->branch->id}/test-certificate")->assertForbidden();
    }
}
