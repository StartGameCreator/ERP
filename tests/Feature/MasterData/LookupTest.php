<?php

namespace Tests\Feature\MasterData;

use App\Models\User;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\TenancyHelpers;
use Tests\TestCase;

class LookupTest extends TestCase
{
    use RefreshDatabase, TenancyHelpers;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->tenantUser(Tenant::factory()->create(), ['people.manage']);
    }

    public function test_cnpj_preenche_o_cadastro(): void
    {
        Http::fake(['brasilapi.com.br/api/cnpj/v1/11222333000181' => Http::response([
            'razao_social' => 'PADARIA SOL LTDA', 'nome_fantasia' => 'PADARIA SOL', 'cep' => '01310100', 'descricao_tipo_de_logradouro' => 'AVENIDA',
            'logradouro' => 'PAULISTA', 'numero' => '1000', 'bairro' => 'BELA VISTA', 'municipio' => 'SAO PAULO', 'uf' => 'SP',
            'codigo_municipio_ibge' => 3550308, 'ddd_telefone_1' => '1133334444', 'descricao_situacao_cadastral' => 'ATIVA',
        ])]);

        $this->actingAs($this->user, 'sanctum')->getJson('/api/v1/lookup/cnpj/11.222.333/0001-81')
            ->assertNotFound(); // a barra no caminho não é aceita: o front-end envia só dígitos

        $this->getJson('/api/v1/lookup/cnpj/11222333000181')->assertOk()
            ->assertJsonPath('data.name', 'PADARIA SOL LTDA')
            ->assertJsonPath('data.street', 'AVENIDA PAULISTA')
            ->assertJsonPath('data.city_ibge', '3550308')
            ->assertJsonPath('data.phone', '1133334444');
    }

    public function test_cnpj_invalido_nem_consulta_o_servico(): void
    {
        Http::fake();

        $this->actingAs($this->user, 'sanctum')->getJson('/api/v1/lookup/cnpj/11222333000182')->assertStatus(422)->assertJsonPath('error.code', 'INVALID_DOCUMENT');
        Http::assertNothingSent();
    }

    public function test_cep_nao_encontrado_responde_404(): void
    {
        Http::fake(['*' => Http::response(['message' => 'not found'], 404)]);

        $this->actingAs($this->user, 'sanctum')->getJson('/api/v1/lookup/cep/99999999')->assertNotFound()->assertJsonPath('error.message', 'CEP não encontrado.');
    }

    public function test_servico_fora_do_ar_responde_503_sem_quebrar(): void
    {
        Http::fake(fn () => throw new ConnectionException('timeout'));

        $this->actingAs($this->user, 'sanctum')->getJson('/api/v1/lookup/cep/01310100')
            ->assertStatus(503)->assertJsonPath('error.code', 'LOOKUP_UNAVAILABLE');
    }
}
