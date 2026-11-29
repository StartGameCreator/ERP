<?php

namespace Tests\Feature\Fiscal;

use App\Modules\MasterData\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * SPED (9.7): EFD ICMS/IPI por estabelecimento e EFD-Contribuições, conferidas com as apurações do mês.
 * Venda padrão em GO para contribuinte: pão 2 × 15,90 + bolo 30,00 (ICMS 6,04 + 5,70 = 11,74), NF-e autorizada.
 */
class SpedTest extends FiscalTestCase
{
    private const ACCOUNTANT = ['name' => 'Contadora Teste', 'cpf' => '529.982.247-25', 'crc' => 'GO-012345/O', 'email' => 'contadora@example.com', 'city_ibge' => '5208707'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->tenantUser($this->tenant, ['sales.view', 'sales.manage', 'stock.view', 'stock.manage', 'fiscal.view', 'fiscal.manage']);
        $this->actingAs($this->user, 'sanctum');
        $this->tenant->forceFill(['legal_name' => 'Padaria São João Ltda'])->save();
        $this->branch2->forceFill(['cnpj' => '11222333000262', 'state_registration' => '0712345600123', 'city_ibge' => '5300108'])->save();
        $this->branch->forceFill(['is_headquarters' => true, 'cnpj' => '11222333000181', 'state_registration' => '109876547', 'city_ibge' => '5208707',
            'address' => ['street' => 'Rua das Flores', 'number' => '10', 'district' => 'Centro', 'zip' => '74000-000']])->save();
        $this->contributorGo->forceFill(['kind' => 'company', 'document' => '11444777000161', 'city_ibge' => '5208707', 'street' => 'Av. Goiás', 'number' => '1'])->save();
        $this->putStock($this->pao, '50');
        $this->putStock($this->bolo, '50');
    }

    /** Venda faturada no dia, com a NF-e na situação pedida. */
    private function sale(string $date, string $status = 'authorized', int $number = 10): string
    {
        $this->travelTo($date);
        $id = $this->postJson('/api/v1/sales-orders', ['type' => 'order', 'branch_id' => $this->branch->id, 'customer_id' => $this->contributorGo->id,
            'items' => [['product_id' => $this->pao->id, 'quantity' => '2'], ['product_id' => $this->bolo->id, 'quantity' => '1']]])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/sales-orders/{$id}/confirm")->assertOk();
        $this->postJson("/api/v1/sales-orders/{$id}/invoice")->assertOk();
        DB::table('fiscal_documents')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'model' => 55, 'series' => 1,
            'number' => $number, 'access_key' => '5226101122233300018155001'.str_pad((string) $number, 19, '0', STR_PAD_LEFT), 'environment' => 2, 'emission_type' => 1,
            'status' => $status, 'source_type' => 'sales_order', 'source_id' => $id, 'total_cents' => DB::table('sales_orders')->where('id', $id)->value('total_cents'),
            'issued_at' => $date, 'xml' => '<x/>', 'created_at' => now(), 'updated_at' => now()]);
        $this->travelTo('2026-11-28 10:00:00');

        return $id;
    }

    /** Compra para revenda de outro estado (SP): ICMS 12% de 100,00 destacado e creditado. */
    private function entry(string $receivedAt): void
    {
        $supplier = Person::factory()->create(['tenant_id' => $this->tenant->id, 'kind' => 'company', 'name' => 'Atacado Paulista', 'document' => '04252011000110',
            'roles' => ['supplier'], 'state' => 'SP', 'city_ibge' => '3550308']);
        $doc = (string) Str::uuid();
        DB::table('inbound_documents')->insert(['id' => $doc, 'tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'access_key' => '35261004252011000110550010000005551000005550',
            'model' => 55, 'series' => 1, 'number' => 555, 'issued_at' => $receivedAt, 'supplier_id' => $supplier->id, 'supplier_document' => '04252011000110', 'supplier_uf' => 'SP',
            'supplier_name' => 'Atacado Paulista', 'products_cents' => 10000, 'total_cents' => 10000, 'totals' => json_encode(['products' => 10000, 'total' => 10000]),
            'status' => 'received', 'received_at' => $receivedAt, 'xml' => '<x/>', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('inbound_document_items')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'inbound_document_id' => $doc, 'position' => 1,
            'supplier_code' => 'B-1', 'description' => 'Bolo atacado', 'cfop' => '6102', 'unit' => 'UN', 'quantity' => 10, 'gross_cents' => 10000, 'product_id' => $this->bolo->id, 'conversion_factor' => 1,
            'taxes' => json_encode(['icms' => ['cst' => '00', 'origin' => '0', 'base_cents' => 10000, 'rate' => '12.00', 'amount_cents' => 1200]]),
            'credits' => json_encode(['icms' => 1200, 'pis_cofins_base' => 8800, 'pis' => 145, 'cofins' => 669, 'nature' => '01']), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function configure(array $codes = []): void
    {
        $this->putJson('/api/v1/fiscal/sped/settings', ['accountant' => self::ACCOUNTANT, 'codes' => $codes])->assertOk();
    }

    /** @return list<list<string>> linhas do arquivo já separadas em campos (sem os "|" das pontas) */
    private function download(string $id): array
    {
        $response = $this->get("/api/v1/fiscal/sped/{$id}/download")->assertOk();
        $content = $response->getContent();
        $this->assertTrue(mb_check_encoding($content, 'ISO-8859-1') && ! mb_check_encoding($content, 'UTF-8'), 'arquivo deve sair em ISO-8859-1');
        $this->assertStringEndsWith("|\r\n", $content);

        return array_map(fn ($l) => explode('|', substr($l, 1, -1)), explode("\r\n", rtrim(mb_convert_encoding($content, 'UTF-8', 'ISO-8859-1'), "\r\n")));
    }

    /** @param  list<list<string>>  $lines @return list<list<string>> */
    private function regs(array $lines, string $reg): array
    {
        return array_values(array_filter($lines, fn ($l) => $l[0] === $reg));
    }

    /** Bloco 9 e os x990 batem com o conteúdo. @param  list<list<string>>  $lines */
    private function assertTotalsConsistent(array $lines): void
    {
        $counts = array_count_values(array_column($lines, 0));
        foreach ($this->regs($lines, '9900') as $l) {
            $this->assertSame($counts[$l[1]] ?? 0, (int) $l[2], "9900 de {$l[1]}");
        }
        $this->assertSame(count($counts), count($this->regs($lines, '9900')));
        $this->assertSame((string) count($lines), $this->regs($lines, '9999')[0][1]);
        foreach ($lines as $l) {
            if (preg_match('/^(.)990$/', $l[0], $m) && $m[1] !== '9') {
                $this->assertSame(count(array_filter($lines, fn ($x) => $x[0][0] === $m[1])), (int) $l[1], "{$l[0]}");
            }
        }
    }

    public function test_efd_icms_ipi_do_estabelecimento_bate_com_a_apuracao(): void
    {
        $this->regime('presumido');
        $this->configure();
        $this->sale('2026-10-15 10:00:00');
        $this->entry('2026-10-20 10:00:00');

        $file = $this->postJson('/api/v1/fiscal/sped', ['kind' => 'icms_ipi', 'period' => '2026-10', 'branch_id' => $this->branch->id])->assertCreated()->json('data');
        $this->assertSame('ok', $file['status'], json_encode($file['report']));
        $lines = $this->download($file['id']);
        $this->assertTotalsConsistent($lines);

        $this->assertSame(['0000', '020', '0', '01102026', '31102026', 'Padaria São João Ltda', '11222333000181', '', 'GO', '109876547', '5208707', '', '', 'A', '1'], $lines[0]);
        $this->assertSame(['0100', 'Contadora Teste', '52998224725', 'GO-012345/O'], array_slice($this->regs($lines, '0100')[0], 0, 4));
        $this->assertSame(['04252011000110', '11444777000161'], array_column($this->regs($lines, '0150'), 1));
        $this->assertSame(['BOLO', 'PAO'], array_column($this->regs($lines, '0200'), 1));

        [$out, $in] = $this->regs($lines, 'C100');
        $this->assertSame(['1', '0', '11444777000161', '55', '00', '1', '10'], array_slice($out, 1, 7));
        $this->assertSame('61,80', $out[11]); // VL_DOC
        $this->assertSame('11,74', $out[21]); // VL_ICMS
        $this->assertSame(['0', '1', '04252011000110', '55', '00', '1', '555'], array_slice($in, 1, 7));
        // Entrada: C170 com o código próprio e CFOP de entrada interestadual para revenda.
        $c170 = $this->regs($lines, 'C170');
        $this->assertCount(1, $c170);
        $this->assertSame(['1', 'BOLO'], array_slice($c170[0], 1, 2));
        $this->assertSame(['000', '2102', '', '100,00', '12,00', '12,00'], [$c170[0][9], $c170[0][10], $c170[0][11], $c170[0][12], $c170[0][13], $c170[0][14]]);
        $this->assertContains(['C190', '000', '2102', '12,00', '100,00', '100,00', '12,00', '0,00', '0,00', '0,00', '0,00', ''], $lines);

        // E110: débitos 11,74 − créditos 12,00 → saldo credor 0,26, sem guia.
        $e110 = $this->regs($lines, 'E110')[0];
        $this->assertSame(['11,74', '12,00', '0,00', '0,26'], [$e110[1], $e110[5], $e110[12], $e110[13]]);
        $this->assertSame([], $this->regs($lines, 'E116'));
        $preview = collect($this->getJson('/api/v1/fiscal/assessments?period=2026-10')->json('data.assessments'))
            ->first(fn ($a) => $a['kind'] === 'icms' && $a['branch']['id'] === $this->branch->id);
        $this->assertSame($preview['details']['credit_balance_next_cents'], $file['report']['totals']['icms_credit_balance_cents']);
        $this->assertSame(['1'], array_slice($this->regs($lines, 'H001')[0], 1));
    }

    public function test_icms_a_recolher_gera_e116_com_vencimento_e_codigo_da_uf(): void
    {
        $this->regime('presumido');
        $this->configure();
        $this->sale('2026-10-15 10:00:00');
        // Sem o código de receita do ICMS da UF, o arquivo sai, mas com o erro apontado.
        $file = $this->postJson('/api/v1/fiscal/sped', ['kind' => 'icms_ipi', 'period' => '2026-10', 'branch_id' => $this->branch->id])->assertCreated()->json('data');
        $this->assertSame('errors', $file['status']);
        $this->assertContains('Informe o código de receita do ICMS (E116) da UF GO nas configurações do SPED.', $file['report']['errors']);

        $this->configure(['GO' => ['icms_rec' => '108']]);
        $lines = $this->download($this->postJson('/api/v1/fiscal/sped', ['kind' => 'icms_ipi', 'period' => '2026-10', 'branch_id' => $this->branch->id])->assertCreated()->json('data.id'));
        $e116 = $this->regs($lines, 'E116');
        $this->assertCount(1, $e116);
        $this->assertSame(['000', '11,74'], array_slice($e116[0], 1, 2));
        $this->assertSame(['108', '102026'], [$e116[0][4], $e116[0][9]]);
        // Saída própria: sem C170 (perfil A, nota emitida pela empresa).
        $this->assertSame([], $this->regs($lines, 'C170'));
    }

    public function test_nota_cancelada_vai_so_com_a_identificacao_e_nota_sem_retorno_fica_fora_com_aviso(): void
    {
        $this->regime('presumido');
        $this->configure(['GO' => ['icms_rec' => '108']]);
        $this->sale('2026-10-15 10:00:00', 'canceled', 11);
        $this->sale('2026-10-16 10:00:00', 'signed', 12);

        $file = $this->postJson('/api/v1/fiscal/sped', ['kind' => 'icms_ipi', 'period' => '2026-10', 'branch_id' => $this->branch->id])->assertCreated()->json('data');
        $lines = $this->download($file['id']);
        $c100 = $this->regs($lines, 'C100');
        $this->assertCount(1, $c100);
        $this->assertSame(['1', '0', '', '55', '02', '1', '11'], array_slice($c100[0], 1, 7));
        $this->assertSame(array_fill(0, 20, ''), array_slice($c100[0], 9));
        $this->assertSame([], $this->regs($lines, 'C190'));
        $this->assertContains('1 nota(s) do mês ainda sem retorno da SEFAZ (assinadas, pendentes ou rejeitadas) não entram no arquivo: 55/1/12.', $file['report']['warnings']);
        $this->assertContains('1 venda(s) faturada(s) no mês sem nota fiscal emitida: ficam fora do arquivo, mas entraram na apuração. Emita as notas ou confira com o contador.', $file['report']['warnings']);
    }

    public function test_bloco_h_traz_o_inventario_na_data_pedida(): void
    {
        $this->regime('presumido');
        $this->configure();
        $this->pao->forceFill(['cost_cents' => 800])->save();
        $this->bolo->forceFill(['cost_cents' => 1500])->save();

        $file = $this->postJson('/api/v1/fiscal/sped', ['kind' => 'icms_ipi', 'period' => '2026-11', 'branch_id' => $this->branch->id, 'inventory_date' => '2026-11-28'])
            ->assertCreated()->json('data');
        $lines = $this->download($file['id']);
        $this->assertTotalsConsistent($lines);
        $h010 = $this->regs($lines, 'H010');
        $this->assertSame(['BOLO', 'PAO'], array_column($h010, 1));
        $values = array_map(fn ($l) => (int) str_replace(',', '', $l[5]), $h010);
        $this->assertSame(['H005', '28112026', number_format(array_sum($values) / 100, 2, ',', ''), '01'], $this->regs($lines, 'H005')[0]);
        $this->assertSame(['50', '50'], array_column($h010, 3));
        $this->assertContains('O mês ainda não terminou: o arquivo é só uma prévia.', $file['report']['warnings']);

        $this->postJson('/api/v1/fiscal/sped', ['kind' => 'icms_ipi', 'period' => '2026-10', 'branch_id' => $this->branch->id, 'inventory_date' => '2026-11-28'])
            ->assertUnprocessable()->assertJsonValidationErrors('inventory_date', 'error.details');
    }

    public function test_efd_contribuicoes_do_presumido_bate_com_o_pis_cofins_cumulativo(): void
    {
        $this->regime('presumido');
        $this->configure();
        $this->sale('2026-10-15 10:00:00');
        $this->entry('2026-10-20 10:00:00'); // no cumulativo, entradas não geram crédito nem entram no arquivo

        $file = $this->postJson('/api/v1/fiscal/sped', ['kind' => 'contribuicoes', 'period' => '2026-10'])->assertCreated()->json('data');
        $this->assertSame('ok', $file['status'], json_encode($file['report']));
        $lines = $this->download($file['id']);
        $this->assertTotalsConsistent($lines);
        $this->assertSame(['2', '', '', '9'], array_slice($this->regs($lines, '0110')[0], 1));
        $this->assertCount(1, $this->regs($lines, 'C100'));
        $this->assertCount(2, $this->regs($lines, 'C170'));

        $pisCofins = collect($this->getJson('/api/v1/fiscal/assessments?period=2026-10')->json('data.assessments'))->firstWhere('kind', 'pis_cofins');
        $money = fn (int $c) => number_format($c / 100, 2, ',', '');
        $m200 = $this->regs($lines, 'M200')[0];
        $this->assertSame([$money($pisCofins['details']['pis_cents']), $money($pisCofins['details']['pis_cents'])], [$m200[8], $m200[12]]);
        $this->assertSame('51', $this->regs($lines, 'M210')[0][1]);
        $this->assertSame(['12', '810902', $money($pisCofins['details']['pis_cents'])], array_slice($this->regs($lines, 'M205')[0], 1));
        $this->assertSame($money($pisCofins['details']['cofins_cents']), $this->regs($lines, 'M600')[0][12]);
    }

    public function test_efd_contribuicoes_do_real_credita_as_entradas(): void
    {
        $this->regime('real', ['irpj_period' => 'quarterly']);
        $this->configure();
        $this->sale('2026-10-15 10:00:00');
        $this->entry('2026-10-20 10:00:00');

        $file = $this->postJson('/api/v1/fiscal/sped', ['kind' => 'contribuicoes', 'period' => '2026-10'])->assertCreated()->json('data');
        $lines = $this->download($file['id']);
        $this->assertTotalsConsistent($lines);
        $this->assertSame(['1', '2', '1', ''], array_slice($this->regs($lines, '0110')[0], 1));
        // Débito do PIS 0,83 − crédito da entrada 1,45 → nada a pagar, saldo de crédito 0,62.
        $m100 = $this->regs($lines, 'M100')[0];
        $this->assertSame(['101', '0', '88,00', '1,6500'], array_slice($m100, 1, 4));
        $this->assertSame(['1,45', '1', '0,83', '0,62'], [$m100[7], $m100[12], $m100[13], $m100[14]]);
        $this->assertSame(['01', '50', '88,00'], array_slice($this->regs($lines, 'M105')[0], 1, 3));
        $m200 = $this->regs($lines, 'M200')[0];
        $this->assertSame(['0,83', '0,83', '0,00', '0,00'], [$m200[1], $m200[2], $m200[4], $m200[12]]);
        $this->assertSame('01', $this->regs($lines, 'M210')[0][1]);
        $this->assertSame([], $this->regs($lines, 'M205'));
        $this->assertSame(1_45, $file['report']['totals']['pis_credits_cents']);
    }

    public function test_simples_nacional_nao_gera_efd_e_configuracoes_sao_validadas(): void
    {
        $this->regime('simples', ['simples_annexes' => ['I']]);
        $this->postJson('/api/v1/fiscal/sped', ['kind' => 'contribuicoes', 'period' => '2026-10'])->assertUnprocessable()->assertJsonValidationErrors('period', 'error.details');

        $this->putJson('/api/v1/fiscal/sped/settings', ['accountant' => ['cpf' => '123'] + self::ACCOUNTANT])->assertUnprocessable();
        $this->putJson('/api/v1/fiscal/sped/settings', ['accountant' => self::ACCOUNTANT, 'codes' => ['GO' => ['icms_rec' => '108']],
            'establishments' => [['branch_id' => $this->branch->id, 'efd_profile' => 'B', 'efd_activity' => 0]]])->assertOk()
            ->assertJsonPath('data.codes.GO.icms_rec', '108')->assertJsonPath('data.establishments.0.efd_profile', 'B');

        $viewer = $this->tenantUser($this->tenant, ['fiscal.view']);
        $this->actingAs($viewer, 'sanctum')->postJson('/api/v1/fiscal/sped', ['kind' => 'contribuicoes', 'period' => '2026-10'])->assertForbidden();
    }
}
