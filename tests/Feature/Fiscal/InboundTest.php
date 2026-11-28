<?php

namespace Tests\Feature\Fiscal;

use App\Modules\Finance\Models\Title;
use App\Modules\Fiscal\Models\InboundDocument;
use App\Modules\MasterData\Models\Person;
use App\Modules\Tenants\Models\Tenant;
use App\Modules\Trade\Models\PurchaseOrder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use ZipArchive;

/** Notas de entrada: importação do XML, vínculos, conferência com o pedido, estoque, custo líquido e contas a pagar. */
class InboundTest extends FiscalTestCase
{
    private const SUPPLIER = '11444777000161';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant->forceFill(['modules' => ['estoque', 'fiscal', 'financeiro'], 'tax_id' => '11222333000181'])->save();
        $this->branch->forceFill(['cnpj' => '11222333000181'])->save();
        $this->user = $this->tenantUser($this->tenant, ['purchases.view', 'purchases.manage', 'stock.view', 'finance.view']);
        $this->actingAs($this->user, 'sanctum');
        $this->regime('real', ['irpj_period' => 'quarterly']);
        $this->pao->forceFill(['barcode' => '7891234567895', 'sped_item_type' => '00'])->save();
    }

    /**
     * NF-e autorizada do fornecedor com: item 1 = 10 kg de farinha (GTIN do pão), item 2 = 2 CX de bolo (código F-200),
     * ICMS 12%, PIS/COFINS CST 01, frete no item 1 e duas duplicatas.
     */
    private function xml(string $key = '52261111444777000161550010000012341000012345', string $recipient = '11222333000181'): string
    {
        $item = fn (int $n, string $code, string $ean, string $name, string $unit, string $qty, string $vProd, string $vFrete, string $vICMS) => <<<XML
<det nItem="{$n}"><prod><cProd>{$code}</cProd><cEAN>{$ean}</cEAN><xProd>{$name}</xProd><NCM>19059090</NCM><CFOP>6102</CFOP><uCom>{$unit}</uCom><qCom>{$qty}</qCom><vUnCom>1</vUnCom><vProd>{$vProd}</vProd><cEANTrib>{$ean}</cEANTrib><uTrib>{$unit}</uTrib><qTrib>{$qty}</qTrib><vUnTrib>1</vUnTrib>{$vFrete}<indTot>1</indTot></prod>
<imposto><ICMS><ICMS00><orig>0</orig><CST>00</CST><modBC>3</modBC><vBC>{$vProd}</vBC><pICMS>12.00</pICMS><vICMS>{$vICMS}</vICMS></ICMS00></ICMS>
<PIS><PISAliq><CST>01</CST><vBC>{$vProd}</vBC><pPIS>1.65</pPIS><vPIS>0.00</vPIS></PISAliq></PIS><COFINS><COFINSAliq><CST>01</CST><vBC>{$vProd}</vBC><pCOFINS>7.60</pCOFINS><vCOFINS>0.00</vCOFINS></COFINSAliq></COFINS></imposto></det>
XML;

        return '<?xml version="1.0" encoding="UTF-8"?><nfeProc xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00"><NFe><infNFe Id="NFe'.$key.'" versao="4.00">'
            .'<ide><cUF>52</cUF><natOp>VENDA</natOp><mod>55</mod><serie>1</serie><nNF>1234</nNF><dhEmi>2026-11-20T10:00:00-03:00</dhEmi><tpNF>1</tpNF><tpAmb>1</tpAmb></ide>'
            .'<emit><CNPJ>'.self::SUPPLIER.'</CNPJ><xNome>Moinho Central Ltda</xNome><IE>109876547</IE><enderEmit><xLgr>Rod. 1</xLgr><nro>10</nro><xBairro>Industrial</xBairro><cMun>5300108</cMun><xMun>Brasilia</xMun><UF>DF</UF></enderEmit><CRT>3</CRT></emit>'
            .'<dest><CNPJ>'.$recipient.'</CNPJ><xNome>Padaria</xNome></dest>'
            .$item(1, 'FAR-10', '7891234567895', 'FARINHA ESPECIAL', 'KG', '10.0000', '100.00', '<vFrete>10.00</vFrete>', '12.00')
            .$item(2, 'F-200', 'SEM GTIN', 'BOLO CX C/ 6', 'CX', '2.0000', '300.00', '', '36.00')
            .'<total><ICMSTot><vBC>400.00</vBC><vICMS>48.00</vICMS><vST>0.00</vST><vProd>400.00</vProd><vFrete>10.00</vFrete><vDesc>0.00</vDesc><vIPI>0.00</vIPI><vNF>410.00</vNF></ICMSTot></total>'
            .'<cobr><dup><nDup>001</nDup><dVenc>2026-12-20</dVenc><vDup>205.00</vDup></dup><dup><nDup>002</nDup><dVenc>2027-01-20</dVenc><vDup>205.00</vDup></dup></cobr>'
            .'</infNFe></NFe><protNFe versao="4.00"><infProt><chNFe>'.$key.'</chNFe><cStat>100</cStat><nProt>152260000012345</nProt></infProt></protNFe></nfeProc>';
    }

    private function upload(array $files): TestResponse
    {
        return $this->post('/api/v1/fiscal/inbound', ['files' => $files], ['Accept' => 'application/json']);
    }

    private function import(): string
    {
        return $this->upload([UploadedFile::fake()->createWithContent('nota.xml', $this->xml())])->assertCreated()->assertJsonPath('data.results.0.status', 'imported')->json('data.results.0.id');
    }

    public function test_importa_cria_fornecedor_e_sugere_produto_pelo_gtin(): void
    {
        $id = $this->import();

        $this->getJson("/api/v1/fiscal/inbound/{$id}")->assertOk()
            ->assertJsonPath('data.number', 1234)->assertJsonPath('data.total_cents', 41000)->assertJsonPath('data.authorized', true)
            ->assertJsonPath('data.items.0.product.id', $this->pao->id)   // pelo GTIN
            ->assertJsonPath('data.items.1.product', null)                // sem vínculo ainda
            ->assertJsonPath('data.installments.1.due_date', '2027-01-20');
        $supplier = Person::withoutGlobalScopes()->where('document', self::SUPPLIER)->sole();
        $this->assertSame(['supplier'], $supplier->roles);
        $this->assertSame('DF', $supplier->state);
    }

    public function test_entrada_com_conversao_custo_liquido_estoque_e_duplicatas(): void
    {
        $id = $this->import();
        $items = $this->getJson("/api/v1/fiscal/inbound/{$id}")->json('data.items');
        // 1 CX de bolo do fornecedor = 6 unidades nossas.
        $this->putJson("/api/v1/fiscal/inbound/{$id}", ['items' => [['item_id' => $items[1]['id'], 'product_id' => $this->bolo->id, 'conversion_factor' => 6]]])->assertOk()
            ->assertJsonPath('data.items.1.product.id', $this->bolo->id);

        $this->postJson("/api/v1/fiscal/inbound/{$id}/receive")->assertOk()->assertJsonPath('data.status', 'received');

        // Farinha: 100 + frete 10 − ICMS 12 − PIS/COFINS sobre (110 − 12 = 98,00): 1,62 + 7,45 → custo 88,93 por 10 kg.
        $this->assertSame(['10.000', '0.000'], $this->stockOf($this->pao));
        $this->assertSame(['12.000', '0.000'], $this->stockOf($this->bolo)); // 2 CX × 6
        $this->assertSame(8893, InboundDocument::query()->findOrFail($id)->items[0]->cost_cents);
        $order = PurchaseOrder::withoutGlobalScopes()->where('invoice_key', '52261111444777000161550010000012341000012345')->sole();
        $this->assertSame(['received', 'xml', 41000], [$order->status, $order->source, $order->payable_cents]);
        $titles = Title::withoutGlobalScopes()->where('document_id', $order->id)->orderBy('due_date')->get(['amount_cents', 'due_date', 'kind']);
        $this->assertSame([[20500, '2026-12-20'], [20500, '2027-01-20']], $titles->map(fn ($t) => [$t->amount_cents, $t->due_date->toDateString()])->all());

        // Próxima nota do mesmo fornecedor: o código F-200 já vem vinculado com o fator 6.
        $next = $this->upload([UploadedFile::fake()->createWithContent('nota2.xml', $this->xml('52261111444777000161550010000012351000012356'))])->json('data.results.0.id');
        $this->getJson("/api/v1/fiscal/inbound/{$next}")->assertJsonPath('data.items.1.product.id', $this->bolo->id)->assertJsonPath('data.items.1.conversion_factor', '6.000000');
    }

    public function test_confere_com_o_pedido_de_compra_e_exige_confirmar_divergencias(): void
    {
        $supplier = Person::factory()->create(['tenant_id' => $this->tenant->id, 'kind' => 'company', 'name' => 'Moinho Central', 'document' => self::SUPPLIER, 'roles' => ['supplier']]);
        $order = PurchaseOrder::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'number' => 77, 'status' => 'sent', 'supplier_id' => $supplier->id, 'issue_date' => '2026-11-10', 'total_cents' => 8000]);
        $order->items()->create(['tenant_id' => $this->tenant->id, 'product_id' => $this->pao->id, 'description' => 'Pão', 'quantity' => '8', 'unit_cost_cents' => 1000, 'total_cents' => 8000, 'position' => 1]);
        $id = $this->import();
        $bolo = $this->getJson("/api/v1/fiscal/inbound/{$id}")->assertJsonPath('data.purchase_order_id', $order->id)->json('data.items.1.id');
        $this->putJson("/api/v1/fiscal/inbound/{$id}", ['purchase_order_id' => $order->id, 'items' => [['item_id' => $bolo, 'product_id' => $this->bolo->id, 'conversion_factor' => 6]]])
            ->assertOk()->assertJsonPath('data.divergences', ['Pão francês: pedido 8.000, nota 10.000.', 'Bolo: está na nota, mas não no pedido 77.']);

        $this->postJson("/api/v1/fiscal/inbound/{$id}/receive")
            ->assertStatus(422)->assertJsonValidationErrors(['divergences' => 'A nota diverge do pedido de compra: confira e confirme para dar entrada mesmo assim.'], 'error.details');
        $this->postJson("/api/v1/fiscal/inbound/{$id}/receive", ['accept_divergences' => true])->assertOk();

        $this->assertSame('received', $order->fresh()->status);                 // o próprio pedido 77 foi recebido
        $this->assertSame(['10.000', '0.000'], $this->stockOf($this->pao));     // pelo que veio na nota
    }

    public function test_recusas_na_importacao(): void
    {
        $this->import();
        $zip = tempnam(sys_get_temp_dir(), 'nfe');
        $archive = new ZipArchive;
        $archive->open($zip, ZipArchive::OVERWRITE);
        $archive->addFromString('repetida.xml', $this->xml());
        $archive->addFromString('outra-empresa.xml', $this->xml('52261111444777000161550010000012361000012367', '07677840000131'));
        $archive->addFromString('ataque.xml', '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><x>&e;</x>');
        $archive->addFromString('leia-me.txt', 'ignorado');
        $archive->close();

        $this->upload([UploadedFile::fake()->createWithContent('lote.zip', (string) file_get_contents($zip))])->assertCreated()
            ->assertJsonPath('data.imported', 0)
            ->assertJsonPath('data.results.0.message', 'A nota 1234 (chave 52261111444777000161550010000012341000012345) já foi importada.')
            ->assertJsonPath('data.results.1.message', 'A nota é para o CNPJ/CPF 07677840000131, que não é de nenhuma filial desta empresa.')
            ->assertJsonPath('data.results.2.message', 'XML com DOCTYPE/ENTITY não é aceito.')
            ->assertJsonCount(3, 'data.results');
    }

    public function test_sem_vinculo_nao_da_entrada_e_descartada_nao_volta(): void
    {
        $id = $this->import();
        $this->postJson("/api/v1/fiscal/inbound/{$id}/receive")
            ->assertStatus(422)->assertJsonValidationErrors(['items' => 'Vincule os itens 2 a produtos antes de dar entrada.'], 'error.details');

        $this->postJson("/api/v1/fiscal/inbound/{$id}/discard")->assertOk()->assertJsonPath('data.status', 'discarded');
        $this->postJson("/api/v1/fiscal/inbound/{$id}/receive")->assertStatus(422)->assertJsonValidationErrors(['status' => 'Esta nota já foi descartada.'], 'error.details');
        $this->assertSame(['0.000', '0.000'], $this->stockOf($this->pao));
    }

    public function test_permissoes_e_isolamento(): void
    {
        $id = $this->import();
        $this->actingAs($this->tenantUser($this->tenant, ['purchases.view']), 'sanctum');
        $this->getJson("/api/v1/fiscal/inbound/{$id}")->assertOk();
        $this->postJson("/api/v1/fiscal/inbound/{$id}/receive")->assertForbidden();

        $other = Tenant::factory()->create(['modules' => ['estoque', 'fiscal']]);
        $this->actingAs($this->tenantUser($other, ['purchases.view', 'purchases.manage']), 'sanctum');
        $this->getJson("/api/v1/fiscal/inbound/{$id}")->assertNotFound();
        $this->assertSame(1, DB::table('inbound_documents')->count());
    }
}
