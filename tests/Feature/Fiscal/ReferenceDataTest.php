<?php

namespace Tests\Feature\Fiscal;

use App\Models\User;
use App\Modules\Fiscal\Services\IcmsRateResolver;
use App\Modules\Fiscal\Services\ReferenceImporter;
use App\Modules\Fiscal\Services\ReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Tabelas oficiais: semeadura, alíquotas de ICMS com vigência, importação de arquivos e consulta pela API. */
class ReferenceDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_semeadura_e_idempotente_e_nao_marca_aliquota_interna_como_validada(): void
    {
        app(ReferenceSeeder::class)->run();
        app(ReferenceSeeder::class)->run();

        $this->assertSame(27 * 26 * 2 + 2, DB::table('fiscal_icms_rates')->count());
        $this->assertSame(0, DB::table('fiscal_icms_rates')->where('kind', 'internal_modal')->where('validated', true)->count());
        $this->assertSame('in', DB::table('fiscal_cfops')->where('code', '1102')->value('direction'));
        $this->assertSame('interstate', DB::table('fiscal_cfops')->where('code', '6102')->value('scope'));
    }

    public function test_aliquota_de_icms_por_operacao_e_vigencia(): void
    {
        app(ReferenceSeeder::class)->run();
        $resolver = app(IcmsRateResolver::class);
        $today = Carbon::parse('2026-11-28');

        $this->assertSame(['19.0000', 'internal_modal', false], $this->pick($resolver->resolve('GO', 'GO', $today)));
        $this->assertSame(['20.0000', 'internal_modal', false], $this->pick($resolver->resolve('DF', 'DF', $today)));
        $this->assertSame(['12.0000', 'interstate', true], $this->pick($resolver->resolve('GO', 'DF', $today)));
        $this->assertSame(['7.0000', 'interstate', true], $this->pick($resolver->resolve('SP', 'GO', $today)));
        $this->assertSame(['4.0000', 'interstate_imported', true], $this->pick($resolver->resolve('GO', 'DF', $today, 1)));
        $this->assertSame(['12.0000', 'interstate', true], $this->pick($resolver->resolve('GO', 'DF', $today, 6)), 'origem 6 (importado sem similar, lista CAMEX) não vai a 4%');
        // Antes da vigência da alíquota de 19% em GO não há regra carregada: o motor não inventa.
        $this->assertNull($resolver->resolve('GO', 'GO', Carbon::parse('2023-03-31')));
    }

    public function test_importa_ncm_do_portal_unico_e_substitui_a_versao_anterior(): void
    {
        Http::preventStrayRequests();
        Http::fake([ReferenceImporter::NCM_URL => Http::response([
            'Data_Ultima_Atualizacao_NCM' => 'Vigente em 01/11/2026',
            'Nomenclaturas' => [
                ['Codigo' => '19', 'Descricao' => 'Preparações à base de cereais', 'Data_Inicio' => '01/04/2022', 'Data_Fim' => '31/12/9999'],
                ['Codigo' => '1905.90.90', 'Descricao' => '-- Outros', 'Data_Inicio' => '01/04/2022', 'Data_Fim' => '31/12/9999', 'Tipo_Ato_Ini' => 'Res Camex', 'Numero_Ato_Ini' => '272', 'Ano_Ato_Ini' => '2021'],
                ['Codigo' => '0101.21.00', 'Descricao' => 'Reprodutores de raça pura', 'Data_Inicio' => '01/04/2022', 'Data_Fim' => '30/06/2024'],
            ],
        ])]);
        DB::table('fiscal_ncms')->insert(['code' => '99999999', 'level' => 8, 'description' => 'antigo', 'valid_from' => '2000-01-01']);

        $this->assertSame(3, app(ReferenceImporter::class)->ncm());

        $this->assertDatabaseMissing('fiscal_ncms', ['code' => '99999999']);
        $this->assertDatabaseHas('fiscal_ncms', ['code' => '19059090', 'level' => 8, 'valid_from' => '2022-04-01', 'valid_until' => null, 'legal_act' => 'Res Camex 272/2021']);
        $this->assertDatabaseHas('fiscal_ncms', ['code' => '01012100', 'valid_until' => '2024-06-30']);
        $this->assertDatabaseHas('fiscal_reference_imports', ['dataset' => 'ncm', 'version' => 'Vigente em 01/11/2026', 'rows' => 3]);
    }

    public function test_importa_municipios_do_ibge(): void
    {
        Http::preventStrayRequests();
        Http::fake([ReferenceImporter::MUNICIPALITIES_URL => Http::response([
            ['id' => 5201108, 'nome' => 'Anápolis', 'microrregiao' => ['mesorregiao' => ['UF' => ['sigla' => 'GO']]]],
            ['id' => 5300108, 'nome' => 'Brasília', 'microrregiao' => null, 'regiao-imediata' => ['regiao-intermediaria' => ['UF' => ['sigla' => 'DF']]]],
        ])]);

        $this->assertSame(2, app(ReferenceImporter::class)->municipalities());

        $this->assertDatabaseHas('ibge_municipalities', ['code' => '5300108', 'name' => 'Brasília', 'uf' => 'DF']);
    }

    public function test_importa_cest_e_cclasstrib_de_csv_guardando_colunas_extras(): void
    {
        $cest = tempnam(sys_get_temp_dir(), 'cest');
        file_put_contents($cest, "\xEF\xBB\xBFcest;segmento;descricao;ncm;inicio;fim;ato\n17.062.00;Alimentícios;Pães;1905.90.90,1905.20;2016-01-01;;\n");
        $classTrib = tempnam(sys_get_temp_dir(), 'ctrib');
        file_put_contents($classTrib, "cclasstrib;cst;descricao;reducao_ibs;reducao_cbs;inicio;fim;ato;ind_nfe\n200003;200;Produtos hortícolas;60,00;60,00;2026-01-01;;LC 214/2025 art. 137;1\n");

        app(ReferenceImporter::class)->cest($cest);
        app(ReferenceImporter::class)->classTrib($classTrib);

        $row = DB::table('fiscal_cests')->first();
        $this->assertSame(['1706200', 'Convênio ICMS 142/2018', ['19059090', '190520']], [$row->code, $row->legal_act, json_decode($row->ncm_prefixes)]);
        $class = DB::table('fiscal_class_trib')->first();
        $this->assertSame(['200003', '200', '60.0000', ['ind_nfe' => '1']], [$class->code, $class->cst, $class->ibs_reduction_pct, json_decode($class->attributes, true)]);
    }

    public function test_csv_sem_coluna_obrigatoria_nao_apaga_a_tabela_atual(): void
    {
        DB::table('fiscal_cests')->insert(['code' => '1706200', 'description' => 'Pães', 'ncm_prefixes' => '[]', 'valid_from' => '2016-01-01']);
        $file = tempnam(sys_get_temp_dir(), 'cest');
        file_put_contents($file, "cest;descricao\n1706200;Pães\n");

        try {
            app(ReferenceImporter::class)->cest($file);
            $this->fail('Deveria recusar o arquivo.');
        } catch (\RuntimeException) {
            $this->assertSame(1, DB::table('fiscal_cests')->count());
        }
    }

    public function test_consulta_de_ncm_por_codigo_e_por_descricao_so_traz_vigentes_de_8_digitos(): void
    {
        $this->travelTo('2026-11-28');
        DB::table('fiscal_ncms')->insert([
            ['code' => '1905', 'level' => 4, 'description' => 'Produtos de padaria', 'valid_from' => '2022-04-01', 'valid_until' => null],
            ['code' => '19059090', 'level' => 8, 'description' => 'Outros produtos de padaria', 'valid_from' => '2022-04-01', 'valid_until' => null],
            ['code' => '19059010', 'level' => 8, 'description' => 'Pão de forma (extinto)', 'valid_from' => '2022-04-01', 'valid_until' => '2024-06-30'],
        ]);
        $this->actingAs(User::factory()->create(), 'sanctum');

        $this->getJson('/api/v1/fiscal/reference/ncms?search=1905.90')->assertOk()->assertJsonPath('data.*.code', ['19059090']);
        $this->getJson('/api/v1/fiscal/reference/ncms?search=padaria')->assertOk()->assertJsonPath('data.*.code', ['19059090']);
    }

    public function test_consultas_de_referencia_exigem_login(): void
    {
        $this->getJson('/api/v1/fiscal/reference/icms-rate?origin=GO&destination=DF')->assertUnauthorized();
    }

    public function test_api_de_aliquota_e_municipios(): void
    {
        app(ReferenceSeeder::class)->run();
        DB::table('ibge_municipalities')->insert([['code' => '5201108', 'name' => 'Anápolis', 'uf' => 'GO'], ['code' => '5300108', 'name' => 'Brasília', 'uf' => 'DF']]);
        $this->actingAs(User::factory()->create(), 'sanctum');

        $this->getJson('/api/v1/fiscal/reference/icms-rate?origin=GO&destination=DF&date=2026-11-28&product_origin=2')
            ->assertOk()->assertJsonPath('data.rate', '4.0000')->assertJsonPath('data.kind', 'interstate_imported');
        $this->getJson('/api/v1/fiscal/reference/municipalities?uf=GO')->assertOk()->assertJsonPath('data.*.name', ['Anápolis']);
        $this->getJson('/api/v1/fiscal/reference/municipalities?uf=XX')->assertUnprocessable();
    }

    /** @return array{0: string, 1: string, 2: bool} */
    private function pick(?array $rate): array
    {
        return [$rate['rate'], $rate['kind'], $rate['validated']];
    }
}
