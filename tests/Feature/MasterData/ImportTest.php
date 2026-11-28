<?php

namespace Tests\Feature\MasterData;

use App\Models\User;
use App\Modules\MasterData\Models\Category;
use App\Modules\MasterData\Models\Person;
use App\Modules\MasterData\Models\Product;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\TenancyHelpers;
use Tests\TestCase;

class ImportTest extends TestCase
{
    use RefreshDatabase, TenancyHelpers;

    private Tenant $tenant;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::factory()->create();
        $this->user = $this->tenantUser($this->tenant, ['people.manage', 'products.manage']);
    }

    private function upload(string $entity, string $csv, bool $commit): TestResponse
    {
        return $this->actingAs($this->user, 'sanctum')->post("/api/v1/imports/{$entity}", [
            'file' => UploadedFile::fake()->createWithContent('dados.csv', $csv), 'commit' => $commit ? '1' : '0',
        ], ['Accept' => 'application/json']);
    }

    private const PEOPLE_HEADER = 'tipo;nome;nome_fantasia;cpf_cnpj;inscricao_estadual;papeis;email;telefone;cep;logradouro;numero;complemento;bairro;cidade;uf';

    public function test_modelo_traz_cabecalho_e_exemplo(): void
    {
        $this->actingAs($this->user, 'sanctum')->get('/api/v1/imports/products/template')
            ->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="modelo-produtos.csv"')
            ->assertSee('tipo;codigo;nome;unidade', false);
    }

    public function test_previa_aponta_linha_coluna_e_motivo_sem_gravar(): void
    {
        $csv = self::PEOPLE_HEADER."\n"
            ."J;Padaria Sol;;11.222.333/0001-81;;cliente;;;;;;;;;SP\n"
            ."J;CNPJ Errado;;11.222.333/0001-82;;cliente;;;;;;;;;SP\n"
            ."F;Ana;;529.982.247-25;;vendedor;;;;;;;;;SP\n"
            ."J;Duplicada;;11222333000181;;fornecedor;;;;;;;;;SP\n";

        $this->upload('people', $csv, false)->assertOk()
            ->assertJsonPath('data.total', 4)
            ->assertJsonPath('data.valid', 1)
            ->assertJsonFragment(['line' => 3, 'column' => 'cpf_cnpj', 'message' => 'CNPJ inválido.'])
            ->assertJsonFragment(['line' => 4, 'column' => 'papeis'])
            ->assertJsonFragment(['line' => 5, 'column' => 'cpf_cnpj', 'message' => 'Repetido no arquivo (linha 2).']);

        $this->assertSame(0, Person::withoutGlobalScopes()->count());
    }

    public function test_com_qualquer_erro_nada_e_importado(): void
    {
        $csv = self::PEOPLE_HEADER."\nJ;Boa;;11222333000181;;cliente;;;;;;;;;SP\nJ;Ruim;;123;;cliente;;;;;;;;;SP\n";

        $this->upload('people', $csv, true)->assertStatus(422)->assertJsonPath('error.code', 'IMPORT_INVALID');

        $this->assertSame(0, Person::withoutGlobalScopes()->count());
    }

    public function test_importa_pessoas_validas_na_empresa_do_usuario(): void
    {
        $csv = self::PEOPLE_HEADER."\nJ;Padaria Sol;Sol;11.222.333/0001-81;;cliente,fornecedor;contato@sol.com.br;;01310-100;Av. Paulista;1000;;Bela Vista;São Paulo;sp\n";

        $this->upload('people', $csv, true)->assertOk()->assertJsonPath('data.imported', 1);

        $person = Person::withoutGlobalScopes()->sole();
        $this->assertSame([$this->tenant->id, '11222333000181', ['customer', 'supplier'], 'SP'], [$person->tenant_id, $person->document, $person->roles, $person->state]);
    }

    public function test_importa_produtos_de_csv_do_excel_e_cria_categoria(): void
    {
        // Excel em português: Windows-1252 e separador ";" ("Pão" e "Serviço" com acento).
        $csv = mb_convert_encoding(
            "tipo;codigo;nome;unidade;categoria;codigo_barras;ncm;cest;origem;custo;preco\n"
            ."produto;PAO-001;Pão francês;kg;Padaria;7894900011517;1905.90.90;;0;8,50;15,90\n"
            ."serviço;SRV-1;Entrega;UN;;;;;;;1.200,00\n",
            'Windows-1252', 'UTF-8'
        );

        $this->upload('products', $csv, true)->assertOk()->assertJsonPath('data.imported', 2);

        $pao = Product::withoutGlobalScopes()->where('code', 'PAO-001')->sole();
        $this->assertSame(['Pão francês', 1590, 850, '19059090'], [$pao->name, $pao->price_cents, $pao->cost_cents, $pao->ncm]);
        $this->assertSame(120000, Product::withoutGlobalScopes()->where('code', 'SRV-1')->value('price_cents'));
        $this->assertSame('Padaria', Category::withoutGlobalScopes()->find($pao->category_id)?->name);
    }

    public function test_produto_com_unidade_inexistente_e_preco_invalido(): void
    {
        $csv = "tipo,codigo,nome,unidade,categoria,codigo_barras,ncm,cest,origem,custo,preco\nproduto,X1,Item,TONEL,,,,,,,abc\n";

        $this->upload('products', $csv, false)->assertOk()
            ->assertJsonFragment(['line' => 2, 'column' => 'unidade', 'message' => 'Unidade "TONEL" não cadastrada.'])
            ->assertJsonFragment(['line' => 2, 'column' => 'preco', 'message' => 'Informe o preço (use 12,50).']);
    }

    public function test_cabecalho_errado_e_recusado(): void
    {
        $this->upload('people', "nome;documento\nAna;123\n", false)->assertOk()
            ->assertJsonPath('data.errors.0.message', 'Colunas ausentes no cabeçalho. Use o modelo.');
    }
}
