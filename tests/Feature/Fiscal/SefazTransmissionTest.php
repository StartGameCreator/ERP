<?php

namespace Tests\Feature\Fiscal;

use App\Modules\Fiscal\Models\FiscalDocument;
use App\Modules\Fiscal\Models\FiscalDocumentEvent;
use App\Modules\MasterData\Models\Person;
use Illuminate\Support\Facades\DB;

/**
 * Transmissão à SEFAZ (9.4B) contra a SEFAZ simulada: autorização (NF-e pela fila, NFC-e na hora), contingência
 * off-line automática da NFC-e, duplicidade, rejeição com número a inutilizar, cancelamento, carta de correção,
 * SVC e EPEC, e as novas tentativas pelo agendador.
 */
class SefazTransmissionTest extends FiscalTestCase
{
    private Person $buyer;

    private Person $consumer;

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
        $this->consumer = Person::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Consumidor', 'document' => null, 'roles' => ['customer'], 'state' => 'GO', 'ie_indicator' => 9]);
        $this->bolo->forceFill(['ncm' => '19059090'])->save();
        $this->user = $this->tenantUser($this->tenant, ['sales.view', 'sales.manage', 'stock.view', 'stock.manage', 'fiscal.view', 'fiscal.manage', 'fiscal.issue']);
        $this->actingAs($this->user, 'sanctum');
        $this->regime('real', ['irpj_period' => 'quarterly']);
        $this->putStock($this->pao, '20');
        $this->putStock($this->bolo, '20');
        $this->postJson("/api/v1/fiscal/emitters/{$this->branch->id}/test-certificate")->assertOk();
        $this->putJson("/api/v1/fiscal/emitters/{$this->branch->id}", ['nfe_series' => 1, 'nfe_next_number' => 1, 'nfce_series' => 2, 'nfce_next_number' => 1,
            'csc_id' => '1', 'csc_token' => 'TESTE-CSC-0123456789ABCDEF'])->assertOk();
    }

    private function issue(int $model): array
    {
        $id = $this->postJson('/api/v1/sales-orders', ['type' => 'order', 'branch_id' => $this->branch->id, 'customer_id' => ($model === 65 ? $this->consumer : $this->buyer)->id,
            'items' => [['product_id' => $this->pao->id, 'quantity' => '1'], ['product_id' => $this->bolo->id, 'quantity' => '1']]])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/sales-orders/{$id}/confirm")->assertOk();
        $this->postJson("/api/v1/sales-orders/{$id}/invoice")->assertOk();

        return $this->postJson('/api/v1/fiscal/documents', ['sales_order_id' => $id, 'model' => $model])->assertCreated()->json('data');
    }

    private function doc(string $id): FiscalDocument
    {
        return FiscalDocument::query()->findOrFail($id);
    }

    /** Dígito da forma de emissão dentro da chave (posição 35). */
    private static function tpEmis(string $key): string
    {
        return $key[34];
    }

    public function test_nfe_pela_fila_e_nfce_na_hora_saem_autorizadas_com_o_protocolo(): void
    {
        $nfe = $this->issue(55);
        $this->assertSame('authorized', $nfe['status']);
        $this->assertNotNull($nfe['protocol']);
        $this->assertSame(['authorize', 'receipt'], array_column(array_slice($this->sefaz->calls, -2), 0));
        $this->assertFalse($this->sefaz->calls[array_key_last($this->sefaz->calls) - 1][1][1]); // NF-e: lote assíncrono
        $proc = $this->doc($nfe['id'])->authorized_xml;
        $this->assertStringContainsString('<nfeProc', $proc);
        $this->assertStringContainsString("<nProt>{$nfe['protocol']}</nProt>", $proc);
        $this->assertNotNull($nfe['cancel_until']);

        $nfce = $this->issue(65);
        $this->assertSame('authorized', $nfce['status']);
        $this->assertTrue(collect($this->sefaz->calls)->where(0, 'authorize')->last()[1][1]); // NFC-e: síncrona
        $this->get("/api/v1/fiscal/documents/{$nfce['id']}/xml")->assertOk()->assertSee('<nfeProc', false);
    }

    public function test_nfce_sem_resposta_da_sefaz_vira_contingencia_offline_e_e_enviada_depois(): void
    {
        $this->sefaz->authorize = ['unavailable'];
        $nfce = $this->issue(65);

        $this->assertSame('contingency', $nfce['status']);
        $this->assertSame(9, $nfce['emission_type']);
        $this->assertSame('9', self::tpEmis($nfce['access_key']));
        $this->assertNotNull($nfce['previous_access_key']);
        $this->assertSame(1, $nfce['number']); // mesmo número, outra chave
        $xml = $this->doc($nfce['id'])->xml;
        $this->assertStringContainsString('<tpEmis>9</tpEmis>', $xml);
        $this->assertStringContainsString('<xJust>SEFAZ sem resposta no momento da venda</xJust>', $xml);
        $this->assertStringStartsWith('%PDF', $this->get("/api/v1/fiscal/documents/{$nfce['id']}/danfe")->assertOk()->getContent());

        // O agendador só reenvia depois da próxima tentativa.
        $this->artisan('erp:fiscal:transmit')->assertSuccessful();
        $this->assertSame('contingency', $this->doc($nfce['id'])->status);
        $this->travel(3)->minutes();
        $this->artisan('erp:fiscal:transmit')->assertSuccessful();
        $doc = $this->doc($nfce['id']);
        $this->assertSame(['authorized', 9], [$doc->status, $doc->emission_type]);
    }

    public function test_offline_com_a_original_ja_autorizada_adota_a_original(): void
    {
        $this->sefaz->authorize = ['unavailable', 'duplicate_key'];
        $nfce = $this->issue(65);
        $original = FiscalDocumentEvent::query()->where('document_id', $nfce['id'])->where('type', 'offline')->value('request_xml');
        $this->sefaz->known[$nfce['previous_access_key']] = $original; // a primeira tentativa tinha chegado à SEFAZ

        $sent = $this->postJson("/api/v1/fiscal/documents/{$nfce['id']}/transmit")->assertOk()->json('data');
        $this->assertSame(['authorized', 1, $nfce['previous_access_key'], null], [$sent['status'], $sent['emission_type'], $sent['access_key'], $sent['previous_access_key']]);
        $this->assertStringContainsString('<tpEmis>1</tpEmis>', $this->doc($nfce['id'])->authorized_xml);
    }

    public function test_nfe_sem_resposta_fica_na_fila_e_o_agendador_tenta_de_novo(): void
    {
        $this->sefaz->authorize = ['unavailable', 'paralyzed'];
        $nfe = $this->issue(55);
        $this->assertSame(['signed', 1], [$nfe['status'], $nfe['attempts']]);
        $this->assertStringContainsString('Tempo esgotado', $nfe['last_error']);

        $this->travel(2)->minutes();
        $this->artisan('erp:fiscal:transmit')->assertSuccessful();
        $doc = $this->doc($nfe['id']);
        $this->assertSame(['signed', 2], [$doc->status, $doc->attempts]); // 108 = paralisado: também tenta de novo
        $this->assertStringContainsString('Paralisado', $doc->last_error);

        $this->travel(6)->minutes();
        $this->artisan('erp:fiscal:transmit')->assertSuccessful();
        $this->assertSame('authorized', $this->doc($nfe['id'])->status);
    }

    public function test_rejeitada_libera_o_pedido_e_o_numero_vai_para_inutilizar(): void
    {
        $this->sefaz->authorize = ['rejected'];
        $nfe = $this->issue(55);
        $doc = $this->doc($nfe['id']);
        $this->assertSame(['rejected', 778], [$doc->status, $doc->status_code]);

        $gaps = $this->getJson('/api/v1/fiscal/number-gaps')->assertOk()->json('data');
        $this->assertSame([['pending', 55, 1, 1, 1]], array_map(fn ($g) => [$g['status'], $g['model'], $g['series'], $g['number_from'], $g['number_to']], $gaps));

        // O pedido pode ganhar nova nota (próximo número).
        $again = $this->postJson('/api/v1/fiscal/documents', ['sales_order_id' => $doc->source_id, 'model' => 55])->assertCreated()->json('data');
        $this->assertSame([2, 'authorized'], [$again['number'], $again['status']]);

        $payload = ['branch_id' => $this->branch->id, 'model' => 55, 'series' => 1, 'number_from' => 1, 'number_to' => 2, 'justification' => 'Nota rejeitada e refeita com outro numero'];
        $this->postJson('/api/v1/fiscal/number-gaps', $payload)->assertStatus(422)->assertJsonValidationErrors(['number_from'], 'error.details'); // a 2 foi usada
        $this->postJson('/api/v1/fiscal/number-gaps', ['number_to' => 1] + $payload)->assertCreated()->assertJsonPath('data.status', 'voided');
        $this->assertSame(['voided'], array_column($this->getJson('/api/v1/fiscal/number-gaps')->json('data'), 'status'));
    }

    public function test_cancelamento_no_prazo_e_carta_de_correcao_numerada(): void
    {
        $nfe = $this->issue(55);
        $this->postJson("/api/v1/fiscal/documents/{$nfe['id']}/correction", ['text' => 'curto'])->assertStatus(422);
        $this->postJson("/api/v1/fiscal/documents/{$nfe['id']}/correction", ['text' => 'Corrige o endereco de entrega para Rua 2'])->assertCreated()->assertJsonPath('data.sequence', 1);
        $this->postJson("/api/v1/fiscal/documents/{$nfe['id']}/correction", ['text' => 'Corrige o volume transportado para 2 caixas'])->assertCreated()->assertJsonPath('data.sequence', 2);

        $this->postJson("/api/v1/fiscal/documents/{$nfe['id']}/cancel", ['justification' => 'Cliente desistiu da compra antes da entrega'])->assertOk()
            ->assertJsonPath('data.status', 'canceled');
        $this->assertSame([$nfe['access_key'], $nfe['protocol']], array_slice(collect($this->sefaz->calls)->firstWhere(0, 'cancel')[1], 0, 2));
        $this->postJson("/api/v1/fiscal/documents/{$nfe['id']}/correction", ['text' => 'Corrige o volume transportado para 3 caixas'])->assertStatus(422);
        $cancel = FiscalDocumentEvent::query()->where('document_id', $nfe['id'])->where('type', 'cancel')->sole();
        $this->get("/api/v1/fiscal/documents/{$nfe['id']}/events/{$cancel->id}/xml")->assertOk()->assertSee('<procEventoNFe>', false);

        // NFC-e: sem carta de correção e cancelamento só em 30 minutos.
        $nfce = $this->issue(65);
        $this->postJson("/api/v1/fiscal/documents/{$nfce['id']}/correction", ['text' => 'Corrige o endereco de entrega para Rua 2'])->assertStatus(422);
        $this->travel(31)->minutes();
        $this->postJson("/api/v1/fiscal/documents/{$nfce['id']}/cancel", ['justification' => 'Cliente desistiu da compra no caixa'])->assertStatus(422)
            ->assertJsonValidationErrors(['document'], 'error.details');
    }

    public function test_cancelamento_recusado_pela_sefaz_mantem_a_nota_autorizada(): void
    {
        $nfe = $this->issue(55);
        $this->sefaz->eventCode = '501';
        $this->postJson("/api/v1/fiscal/documents/{$nfe['id']}/cancel", ['justification' => 'Cliente desistiu da compra antes da entrega'])->assertStatus(422);
        $this->assertSame('authorized', $this->doc($nfe['id'])->status);
    }

    public function test_svc_e_epec_para_nfe_quando_a_sefaz_da_uf_cai(): void
    {
        $this->sefaz->online = false;
        $this->getJson("/api/v1/fiscal/emitters/{$this->branch->id}/status?model=55")->assertOk()
            ->assertJsonPath('data.online', false)->assertJsonPath('data.suggestion', 'A SEFAZ não está respondendo: ative a contingência (SVC ou EPEC) para continuar emitindo NF-e.');
        $this->sefaz->online = true;

        // Goiás usa a SVC-RS (tpEmis 7).
        $this->postJson("/api/v1/fiscal/emitters/{$this->branch->id}/contingency", ['model' => 55, 'mode' => 'svc', 'reason' => 'curto'])->assertStatus(422);
        $this->postJson("/api/v1/fiscal/emitters/{$this->branch->id}/contingency", ['model' => 55, 'mode' => 'svc', 'reason' => 'SEFAZ GO fora do ar desde 10h'])
            ->assertOk()->assertJsonPath('data.contingency.type', 7);
        $svc = $this->issue(55);
        $this->assertSame(['7', 7, 'authorized'], [self::tpEmis($svc['access_key']), $svc['emission_type'], $svc['status']]);
        $this->assertSame(7, collect($this->sefaz->calls)->where(0, 'authorize')->last()[1][2]);

        // EPEC: registra no Ambiente Nacional e a nota circula; autoriza quando a SEFAZ voltar.
        $this->postJson("/api/v1/fiscal/emitters/{$this->branch->id}/contingency", ['model' => 55, 'mode' => 'epec', 'reason' => 'SEFAZ GO e SVC fora do ar'])->assertOk();
        $epec = $this->issue(55);
        $this->assertSame(['4', 'contingency'], [self::tpEmis($epec['access_key']), $epec['status']]);
        $this->assertTrue(FiscalDocumentEvent::query()->where('document_id', $epec['id'])->where('type', 'epec')->where('status_code', 136)->exists());
        $this->deleteJson("/api/v1/fiscal/emitters/{$this->branch->id}/contingency?model=55")->assertOk()->assertJsonPath('data.contingency', null);
        $this->travel(6)->minutes();
        $this->artisan('erp:fiscal:transmit')->assertSuccessful();
        $this->assertSame('authorized', $this->doc($epec['id'])->status);
    }

    public function test_nfce_offline_ligada_a_mao_ja_nasce_em_contingencia(): void
    {
        $this->postJson("/api/v1/fiscal/emitters/{$this->branch->id}/contingency", ['model' => 65, 'mode' => 'svc', 'reason' => 'Internet da loja caiu agora'])->assertStatus(422);
        $this->postJson("/api/v1/fiscal/emitters/{$this->branch->id}/contingency", ['model' => 65, 'mode' => 'offline', 'reason' => 'Internet da loja caiu agora'])
            ->assertOk()->assertJsonPath('data.nfce_offline.reason', 'Internet da loja caiu agora');
        $calls = count($this->sefaz->calls);
        $nfce = $this->issue(65);
        $this->assertSame(['contingency', 9, null], [$nfce['status'], $nfce['emission_type'], $nfce['previous_access_key']]);
        $this->assertCount($calls, $this->sefaz->calls); // nem tentou a SEFAZ
    }
}
