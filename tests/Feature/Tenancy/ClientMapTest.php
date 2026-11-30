<?php

namespace Tests\Feature\Tenancy;

use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\TenancyHelpers;
use Tests\TestCase;

/** Mapa de clientes: revendedores e empresas por UF e município; revendedor só vê as empresas dele. */
class ClientMapTest extends TestCase
{
    use RefreshDatabase, TenancyHelpers;

    private Reseller $goiania;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('ibge_municipalities')->insert([['code' => '5208707', 'name' => 'Goiânia', 'uf' => 'GO'], ['code' => '5201108', 'name' => 'Anápolis', 'uf' => 'GO'],
            ['code' => '5300108', 'name' => 'Brasília', 'uf' => 'DF']]);
        $this->goiania = Reseller::factory()->create(['name' => 'Revenda Goiânia', 'uf' => 'GO', 'city_ibge' => '5208707']);
        Reseller::factory()->create(['name' => 'Revenda Brasília', 'uf' => 'DF', 'city_ibge' => '5300108']);
        Reseller::factory()->create(['name' => 'Revenda sem endereço']);
        // Empresa: localização = filial matriz (mesmo que outra filial seja de outro estado).
        $padaria = Tenant::factory()->for($this->goiania)->create(['trade_name' => 'Padaria GO']);
        Branch::factory()->for($padaria)->create(['uf' => 'DF', 'city_ibge' => '5300108', 'is_headquarters' => false]);
        Branch::factory()->for($padaria)->create(['uf' => 'GO', 'city_ibge' => '5201108', 'is_headquarters' => true]);
        $mercado = Tenant::factory()->for($this->goiania)->create(['trade_name' => 'Mercado GO']);
        Branch::factory()->for($mercado)->create(['uf' => 'GO', 'city_ibge' => '5201108', 'is_headquarters' => true]);
        Tenant::factory()->create(['trade_name' => 'Loja de outro revendedor']);
    }

    public function test_plataforma_ve_revendedores_e_empresas_por_estado_e_cidade(): void
    {
        $this->actingAs($this->platformAdmin(), 'sanctum');

        $resellers = $this->getJson('/api/v1/dashboard/client-map?kind=resellers')->assertOk()->json('data');
        $this->assertSame([4, 2, 2], [$resellers['total'], $resellers['located'], $resellers['without_location']]); // + o revendedor da empresa de fora
        $this->assertEqualsCanonicalizing([['uf' => 'GO', 'count' => 1], ['uf' => 'DF', 'count' => 1]], $resellers['by_uf']);
        $go = collect($resellers['items'])->firstWhere('name', 'Revenda Goiânia');
        $this->assertSame(['GO', 'Goiânia', '2 empresa(s)'], [$go['uf'], $go['city'], $go['detail']]);

        $tenants = $this->getJson('/api/v1/dashboard/client-map?kind=tenants')->assertOk()->json('data');
        $this->assertSame([3, 2], [$tenants['total'], $tenants['located']]);
        $this->assertSame([['uf' => 'GO', 'city_ibge' => '5201108', 'city' => 'Anápolis', 'count' => 2]], $tenants['by_city']);
    }

    public function test_revendedor_ve_so_as_proprias_empresas_e_nao_ve_revendedores(): void
    {
        $this->actingAs($this->resellerUser($this->goiania, ['tenants.view']), 'sanctum');

        $this->getJson('/api/v1/dashboard/client-map?kind=resellers')->assertForbidden();
        $tenants = $this->getJson('/api/v1/dashboard/client-map?kind=tenants')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['Padaria GO', 'Mercado GO'], array_column($tenants['items'], 'name'));
    }

    public function test_municipio_do_revendedor_tem_de_ser_da_uf(): void
    {
        $this->actingAs($this->platformAdmin(), 'sanctum');
        $this->patchJson("/api/v1/resellers/{$this->goiania->id}", ['uf' => 'DF', 'city_ibge' => '5208707'])->assertStatus(422)
            ->assertJsonValidationErrors(['city_ibge' => 'O município informado é de GO, não de DF.'], 'error.details');
        $this->patchJson("/api/v1/resellers/{$this->goiania->id}", ['uf' => 'DF', 'city_ibge' => '5300108'])->assertOk()->assertJsonPath('data.city_ibge', '5300108');
    }
}
