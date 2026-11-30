<?php

namespace Tests\Feature\MasterData;

use App\Models\User;
use App\Modules\MasterData\Models\PaymentMethod;
use App\Modules\MasterData\Models\PriceTable;
use App\Modules\MasterData\Models\PriceTableItem;
use App\Modules\MasterData\Models\Product;
use App\Modules\MasterData\Models\Unit;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\TenancyHelpers;
use Tests\TestCase;

class ProductsTest extends TestCase
{
    use RefreshDatabase, TenancyHelpers;

    private Tenant $tenant;

    private User $user;

    private string $unitKg;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::factory()->create();
        $this->user = $this->tenantUser($this->tenant, ['products.view', 'products.manage']);
        $this->unitKg = Unit::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('code', 'KG')->value('id');
    }

    private function createProduct(array $overrides = []): TestResponse
    {
        return $this->actingAs($this->user, 'sanctum')->postJson('/api/v1/products', $overrides + [
            'type' => 'product', 'code' => 'PAO-001', 'name' => 'Pão francês', 'unit_id' => $this->unitKg,
            'barcode' => '789-4900011517', 'ncm' => '1905.90.90', 'price_cents' => 1590, 'cost_cents' => 850,
        ]);
    }

    private function product(array $attrs = []): Product
    {
        return Product::factory()->create(['tenant_id' => $this->tenant->id] + $attrs);
    }

    public function test_empresa_nova_ja_tem_unidades_formas_condicoes_e_tabela_padrao(): void
    {
        $this->actingAs($this->user, 'sanctum');

        $this->getJson('/api/v1/units')->assertOk()->assertJsonFragment(['code' => 'UN'])->assertJsonFragment(['code' => 'KG']);
        $this->getJson('/api/v1/price-tables')->assertOk()->assertJsonPath('data.0.name', 'Varejo')->assertJsonPath('data.0.is_default', true);
        $this->assertSame(6, PaymentMethod::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->count());
    }

    public function test_cadastra_produto_com_codigos_fiscais_normalizados(): void
    {
        $this->createProduct()->assertCreated()
            ->assertJsonPath('data.barcode', '7894900011517')
            ->assertJsonPath('data.ncm', '19059090')
            ->assertJsonPath('data.unit_code', 'KG');
    }

    public function test_recusa_codigo_de_barras_com_digito_errado(): void
    {
        $this->createProduct(['barcode' => '7891234567890'])->assertStatus(422)
            ->assertJsonValidationErrors(['barcode' => 'Código de barras (GTIN) inválido.'], 'error.details');
    }

    public function test_codigo_do_item_e_unico_sem_diferenciar_maiusculas(): void
    {
        $this->createProduct()->assertCreated();

        $this->createProduct(['code' => 'pao-001', 'barcode' => null])->assertStatus(422)
            ->assertJsonValidationErrors(['code' => 'Já existe um item com este código.'], 'error.details');
    }

    public function test_nao_usa_unidade_de_outra_empresa(): void
    {
        $foreignUnit = Unit::withoutGlobalScopes()->where('tenant_id', Tenant::factory()->create()->id)->value('id');

        $this->createProduct(['unit_id' => $foreignUnit])->assertStatus(422)->assertJsonValidationErrors(['unit_id'], 'error.details');
    }

    public function test_produto_de_outra_empresa_responde_404(): void
    {
        $other = Tenant::factory()->create();
        $foreign = Product::factory()->create(['tenant_id' => $other->id]);

        $this->actingAs($this->user, 'sanctum')->getJson("/api/v1/products/{$foreign->id}")->assertStatus(404);
    }

    public function test_preco_vem_da_tabela_padrao_e_cai_para_o_preco_base(): void
    {
        $withItem = $this->product(['price_cents' => 1000]);
        $withoutItem = $this->product(['price_cents' => 2000]);
        $default = PriceTable::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('is_default', true)->sole();
        PriceTableItem::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'price_table_id' => $default->id, 'product_id' => $withItem->id, 'price_cents' => 900]);
        $this->actingAs($this->user, 'sanctum');

        $this->getJson("/api/v1/products/{$withItem->id}/price")->assertOk()->assertJsonPath('data.price_cents', 900)->assertJsonPath('data.source', 'price_table');
        $this->getJson("/api/v1/products/{$withoutItem->id}/price")->assertOk()->assertJsonPath('data.price_cents', 2000)->assertJsonPath('data.source', 'product');
    }

    public function test_tabela_fora_da_vigencia_nao_vale(): void
    {
        $product = $this->product(['price_cents' => 1000]);
        $promo = PriceTable::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'name' => 'Promoção', 'valid_until' => now()->subDay()]);
        PriceTableItem::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'price_table_id' => $promo->id, 'product_id' => $product->id, 'price_cents' => 500]);

        $this->actingAs($this->user, 'sanctum')->getJson("/api/v1/products/{$product->id}/price?price_table_id={$promo->id}")
            ->assertOk()->assertJsonPath('data.price_cents', 1000);
    }

    public function test_nova_tabela_padrao_substitui_a_anterior(): void
    {
        $this->actingAs($this->user, 'sanctum')->postJson('/api/v1/price-tables', ['name' => 'Atacado', 'is_default' => true])->assertCreated();

        $this->assertSame(['Atacado'], PriceTable::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('is_default', true)->pluck('name')->all());
    }

    public function test_grava_precos_em_lote_e_recusa_produto_de_outra_empresa(): void
    {
        $mine = $this->product();
        $foreign = Product::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $table = PriceTable::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->sole();
        $this->actingAs($this->user, 'sanctum');

        $this->putJson("/api/v1/price-tables/{$table->id}/items", ['items' => [['product_id' => $foreign->id, 'price_cents' => 1]]])
            ->assertStatus(422)->assertJsonValidationErrors(['items.0.product_id'], 'error.details');
        $this->putJson("/api/v1/price-tables/{$table->id}/items", ['items' => [['product_id' => $mine->id, 'price_cents' => 777]]])->assertOk();
        $this->getJson("/api/v1/price-tables/{$table->id}/items")->assertOk()->assertJsonPath('data.0.price_cents', 777);
    }

    public function test_unidade_em_uso_nao_e_excluida(): void
    {
        $product = $this->product();

        $this->actingAs($this->user, 'sanctum')->deleteJson("/api/v1/units/{$product->unit_id}")
            ->assertStatus(422)->assertJsonValidationErrors(['id' => 'Unidade usada em produtos. Desative em vez de excluir.'], 'error.details');
    }

    public function test_condicao_de_pagamento_exige_parcelas_em_ordem(): void
    {
        $manager = $this->tenantUser($this->tenant, ['settings.manage']);

        $this->actingAs($manager, 'sanctum')->postJson('/api/v1/payment-terms', ['name' => '60/30', 'installments' => [60, 30]])
            ->assertStatus(422)->assertJsonValidationErrors(['installments' => 'Informe os dias das parcelas em ordem crescente, sem repetir.'], 'error.details');
        $this->actingAs($manager, 'sanctum')->postJson('/api/v1/payment-terms', ['name' => '28/56', 'installments' => [28, 56]])->assertCreated();
    }

    public function test_subcategoria_so_abaixo_de_categoria_de_primeiro_nivel(): void
    {
        $this->actingAs($this->user, 'sanctum');
        $parent = $this->postJson('/api/v1/categories', ['name' => 'Padaria'])->assertCreated()->json('data.id');
        $child = $this->postJson('/api/v1/categories', ['name' => 'Pães', 'parent_id' => $parent])->assertCreated()->json('data.id');

        $this->postJson('/api/v1/categories', ['name' => 'Integrais', 'parent_id' => $child])->assertStatus(422);
    }
}
