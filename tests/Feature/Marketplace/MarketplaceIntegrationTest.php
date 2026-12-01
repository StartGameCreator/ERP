<?php

namespace Tests\Feature\Marketplace;

use App\Models\User;
use App\Modules\Identity\Models\Role;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Marketplace\Jobs\NotifyMarketplace;
use App\Modules\Marketplace\Models\MarketplaceLink;
use App\Modules\MasterData\Models\Product;
use App\Modules\MasterData\Models\Unit;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use App\Modules\Trade\Models\SalesOrder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\TenancyHelpers;
use Tests\TestCase;

class MarketplaceIntegrationTest extends TestCase
{
    use RefreshDatabase, TenancyHelpers;

    private const KEY = 'chave-de-provisionamento-com-mais-de-32-caracteres';

    private Reseller $reseller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reseller = Reseller::factory()->create();
        config([
            'marketplace.provision_key' => self::KEY,
            'marketplace.reseller_id' => $this->reseller->id,
            'marketplace.modules' => ['estoque', 'financeiro'],
            'marketplace.webhook_hosts' => ['lojasdaquebrada.com.br'],
        ]);
        Notification::fake();
        Http::fake(['lojasdaquebrada.com.br/*' => Http::response(['received' => 1])]);
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function provision(array $overrides = [], string $key = self::KEY): TestResponse
    {
        return $this->withHeaders(['X-Marketplace-Key' => $key])->postJson('/api/v1/marketplace/provision', $overrides + [
            'store_ref' => '42',
            'store_name' => 'Brechó da Vila',
            'owner_name' => 'Maria Dona',
            'owner_email' => 'maria@example.com',
            'webhook_url' => 'https://lojasdaquebrada.com.br/api/webhooks/erp/lojanarua/7?secret=abc',
        ]);
    }

    /** Requisição com o token técnico (Bearer), sem reaproveitar o usuário de requisições anteriores. */
    private function api(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => "Bearer {$token}"]);
    }

    /** @return array{0: Tenant, 1: string, 2: Product} */
    private function connectedStoreWithProduct(int $stock = 10): array
    {
        $data = $this->provision()->assertCreated()->json('data');
        $tenant = Tenant::withoutGlobalScopes()->findOrFail($data['tenant_id']);
        $unit = Unit::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('code', 'UN')->value('id');
        $product = Product::factory()->create(['tenant_id' => $tenant->id, 'code' => 'CAM-01', 'name' => 'Camiseta', 'unit_id' => $unit, 'price_cents' => 4990]);
        if ($stock > 0) {
            $this->api($data['token'])->putJson("/api/v1/marketplace/products/{$product->id}/stock", ['quantity' => $stock])->assertOk();
        }

        return [$tenant, $data['token'], $product];
    }

    private function orderPayload(Product $product, int $quantity = 2, string $externalId = '1001'): array
    {
        return [
            'external_id' => $externalId,
            'customer' => ['name' => 'João Comprador', 'email' => 'JOAO@example.com', 'document' => '529.982.247-25', 'address' => ['city' => 'São Paulo', 'state' => 'sp']],
            'items' => [['product_id' => $product->id, 'quantity' => $quantity, 'unit_price_cents' => 4990]],
            'shipping_cents' => 1500,
        ];
    }

    public function test_provisionamento_exige_a_chave_do_marketplace(): void
    {
        $this->provision([], 'errada-errada-errada-errada-errada-errada')->assertStatus(401);
        $this->assertDatabaseCount('marketplace_links', 0);

        config(['marketplace.provision_key' => '']);
        $this->provision()->assertStatus(503);
    }

    public function test_provisiona_empresa_filial_usuario_tecnico_e_convida_o_dono(): void
    {
        $data = $this->provision()->assertCreated()->assertJsonPath('data.created', true)->assertJsonPath('data.owner_invited', true)->json('data');

        $tenant = Tenant::withoutGlobalScopes()->findOrFail($data['tenant_id']);
        $this->assertSame([$this->reseller->id, 'Brechó da Vila', ['estoque', 'financeiro']], [$tenant->reseller_id, $tenant->trade_name, $tenant->modules]);
        $this->assertTrue(Branch::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('is_headquarters', true)->exists());

        $owner = User::withoutGlobalScopes()->where('email', 'maria@example.com')->firstOrFail();
        $this->assertSame([$tenant->id, 'invited'], [$owner->tenant_id, $owner->status]);
        $this->assertTrue($owner->roles()->where('slug', 'tenant_admin')->exists());

        $this->api($data['token'])->getJson('/api/v1/marketplace/status')->assertOk()->assertJsonPath('data.tenant_id', $tenant->id);
    }

    public function test_provisionar_de_novo_e_idempotente_e_revoga_o_token_anterior(): void
    {
        $first = $this->provision()->assertCreated()->json('data');
        $second = $this->provision()->assertOk()->assertJsonPath('data.created', false)->json('data');

        $this->assertSame($first['tenant_id'], $second['tenant_id']);
        $this->assertSame(1, Tenant::withoutGlobalScopes()->where('reseller_id', $this->reseller->id)->count());
        $this->api($first['token'])->getJson('/api/v1/marketplace/status')->assertStatus(401);
        $this->api($second['token'])->getJson('/api/v1/marketplace/status')->assertOk();
    }

    public function test_papel_tecnico_da_integracao_nao_aparece_nem_vai_para_pessoas(): void
    {
        $tenant = Tenant::withoutGlobalScopes()->findOrFail($this->provision()->assertCreated()->json('data.tenant_id'));
        $admin = $this->tenantUser($tenant, ['roles.manage', 'users.view', 'users.manage']);
        $role = Role::query()->where('slug', 'marketplace_integration')->sole();

        $names = collect($this->actingAs($admin, 'sanctum')->getJson('/api/v1/roles')->assertOk()->json('data'))->pluck('name');
        $this->assertNotContains('Integração do marketplace', $names->all());

        $this->postJson('/api/v1/users', ['name' => 'Pessoa', 'email' => 'pessoa@example.com', 'role_ids' => [$role->id]])->assertStatus(422);
    }

    public function test_webhook_so_para_dominios_do_marketplace(): void
    {
        $this->provision(['webhook_url' => 'https://atacante.example/roubo'])->assertStatus(422);
        $this->provision(['webhook_url' => 'http://lojasdaquebrada.com.br/x'])->assertStatus(422);
    }

    public function test_token_tecnico_nao_abre_o_resto_do_erp_e_token_de_pessoa_nao_abre_a_integracao(): void
    {
        [$tenant, $token] = $this->connectedStoreWithProduct(0);

        $this->api($token)->getJson('/api/v1/products')->assertStatus(403);
        $this->api($token)->getJson('/api/v1/sales-orders?type=order')->assertStatus(403);

        $person = $this->tenantUser($tenant, ['products.view', 'sales.manage']);
        $personal = $person->createToken('celular')->plainTextToken;
        $this->api($personal)->getJson('/api/v1/marketplace/products')->assertStatus(403);

        MarketplaceLink::withoutGlobalScopes()->where('tenant_id', $tenant->id)->update(['active' => false]);
        $this->api($token)->getJson('/api/v1/marketplace/products')->assertStatus(403);
    }

    public function test_catalogo_traz_preco_e_saldo_disponivel_so_da_propria_empresa(): void
    {
        [$tenant, $token, $product] = $this->connectedStoreWithProduct(10);
        $other = Tenant::factory()->create(['modules' => ['estoque']]);
        Product::factory()->create(['tenant_id' => $other->id, 'code' => 'X', 'name' => 'De outra empresa']);

        $rows = $this->api($token)->getJson('/api/v1/marketplace/products')->assertOk()->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame([$product->id, 'CAM-01', 4990, 10, true], [$rows[0]['id'], $rows[0]['code'], $rows[0]['price_cents'], $rows[0]['stock'], $rows[0]['active']]);
    }

    public function test_pedido_vira_pedido_confirmado_reserva_estoque_e_reenvio_nao_duplica(): void
    {
        [$tenant, $token, $product] = $this->connectedStoreWithProduct(10);

        $created = $this->api($token)->postJson('/api/v1/marketplace/orders', $this->orderPayload($product))
            ->assertCreated()->assertJsonPath('data.status', 'confirmed')->assertJsonPath('data.warnings', [])->json('data');
        $again = $this->api($token)->postJson('/api/v1/marketplace/orders', $this->orderPayload($product))->assertOk()->json('data');

        $this->assertSame($created['id'], $again['id']);
        $this->assertSame(1, SalesOrder::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count());
        $order = SalesOrder::withoutGlobalScopes()->with('customer')->findOrFail($created['id']);
        $this->assertSame(['market', 9980, '52998224725', 'joao@example.com', 'SP'], [$order->channel, $order->total_cents, $order->customer->document, $order->customer->email, $order->customer->state]);
        $this->assertStringContainsString('pedido #1001', $order->notes);

        $this->assertSame('2.000', (string) StockBalance::withoutGlobalScopes()->where('product_id', $product->id)->value('reserved'));
        $this->api($token)->getJson('/api/v1/marketplace/products')->assertJsonPath('data.0.stock', 8);
        $this->api($token)->getJson('/api/v1/marketplace/orders/1001')->assertOk()->assertJsonPath('data.id', $created['id']);
    }

    public function test_sem_estoque_o_pedido_nao_se_perde_fica_em_rascunho_com_o_motivo(): void
    {
        [, $token, $product] = $this->connectedStoreWithProduct(1);

        $data = $this->api($token)->postJson('/api/v1/marketplace/orders', $this->orderPayload($product, 5))->assertCreated()->json('data');

        $this->assertSame('draft', $data['status']);
        $this->assertStringContainsString('rascunho', $data['warnings'][0]);
    }

    public function test_reenviar_pedido_em_rascunho_tenta_confirmar_de_novo(): void
    {
        [, $token, $product] = $this->connectedStoreWithProduct(1);
        $this->api($token)->postJson('/api/v1/marketplace/orders', $this->orderPayload($product, 5))->assertCreated()->assertJsonPath('data.status', 'draft');

        $this->api($token)->putJson("/api/v1/marketplace/products/{$product->id}/stock", ['quantity' => 20])->assertOk();
        $this->api($token)->postJson('/api/v1/marketplace/orders', $this->orderPayload($product, 5))
            ->assertOk()->assertJsonPath('data.status', 'confirmed')->assertJsonPath('data.warnings', []);
        $this->assertSame(1, SalesOrder::withoutGlobalScopes()->count());
    }

    public function test_produto_de_outra_empresa_e_recusado(): void
    {
        [, $token] = $this->connectedStoreWithProduct(0);
        $other = Tenant::factory()->create(['modules' => ['estoque']]);
        $foreign = Product::factory()->create(['tenant_id' => $other->id, 'code' => 'X', 'name' => 'Alheio']);

        $this->api($token)->postJson('/api/v1/marketplace/orders', $this->orderPayload($foreign))->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->assertSame(0, SalesOrder::withoutGlobalScopes()->count());
    }

    public function test_cancelar_libera_a_reserva_e_e_idempotente(): void
    {
        [, $token, $product] = $this->connectedStoreWithProduct(10);
        $this->api($token)->postJson('/api/v1/marketplace/orders', $this->orderPayload($product))->assertCreated();

        $this->api($token)->postJson('/api/v1/marketplace/orders/1001/cancel')->assertOk()->assertJsonPath('data.status', 'canceled');
        $this->api($token)->postJson('/api/v1/marketplace/orders/1001/cancel')->assertOk()->assertJsonPath('data.status', 'canceled');

        $this->assertSame('0.000', (string) StockBalance::withoutGlobalScopes()->where('product_id', $product->id)->value('reserved'));
    }

    public function test_nota_exige_o_modulo_fiscal(): void
    {
        [, $token, $product] = $this->connectedStoreWithProduct(10);
        $this->api($token)->postJson('/api/v1/marketplace/orders', $this->orderPayload($product))->assertCreated();

        $this->api($token)->postJson('/api/v1/marketplace/orders/1001/invoice')->assertStatus(422)->assertJsonPath('error.details.fiscal.0', 'A empresa não tem o módulo fiscal liberado.');
    }

    public function test_mudanca_de_estoque_avisa_o_marketplace_uma_vez(): void
    {
        Queue::fake();
        [$tenant, $token, $product] = $this->connectedStoreWithProduct(0);
        Queue::assertPushed(NotifyMarketplace::class); // o próprio produto criado

        $this->api($token)->putJson("/api/v1/marketplace/products/{$product->id}/stock", ['quantity' => 7])->assertOk();
        Queue::assertPushed(NotifyMarketplace::class, fn (NotifyMarketplace $job) => $job->tenantId === $tenant->id);

        (new NotifyMarketplace($tenant->id))->handle();
        Http::assertSent(fn ($r) => str_starts_with($r->url(), 'https://lojasdaquebrada.com.br/api/webhooks/erp/lojanarua/7') && $r['event'] === 'catalog.changed');
        $this->assertNotNull(MarketplaceLink::withoutGlobalScopes()->where('tenant_id', $tenant->id)->value('last_notified_at'));
    }

    /** Mesmo fluxo com o papel restrito do banco (como em produção): o RLS precisa deixar tudo funcionar. */
    public function test_fluxo_completo_com_papel_restrito_e_rls(): void
    {
        $role = 'erp_rls_mkt_'.Str::lower(Str::random(6));
        DB::statement("CREATE ROLE {$role} NOLOGIN NOSUPERUSER NOBYPASSRLS");
        DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO {$role}");
        DB::statement("GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO {$role}");
        DB::statement("SET LOCAL ROLE {$role}");

        $data = $this->provision()->assertCreated()->json('data');
        $other = $this->provision(['store_ref' => '43', 'owner_email' => 'outra@example.com'])->assertCreated()->json('data');

        DB::statement('RESET ROLE');
        $unit = Unit::withoutGlobalScopes()->where('tenant_id', $data['tenant_id'])->where('code', 'UN')->value('id');
        $product = Product::factory()->create(['tenant_id' => $data['tenant_id'], 'code' => 'RLS-1', 'name' => 'Boné', 'unit_id' => $unit, 'price_cents' => 2500]);
        DB::statement("SET LOCAL ROLE {$role}");

        $this->api($data['token'])->putJson("/api/v1/marketplace/products/{$product->id}/stock", ['quantity' => 5])->assertOk();
        $this->api($data['token'])->postJson('/api/v1/marketplace/orders', $this->orderPayload($product))->assertCreated()->assertJsonPath('data.status', 'confirmed');
        $this->api($data['token'])->getJson('/api/v1/marketplace/products')->assertOk()->assertJsonPath('data.0.stock', 3);
        $this->api($data['token'])->postJson('/api/v1/marketplace/orders/1001/cancel')->assertOk()->assertJsonPath('data.status', 'canceled');

        // A outra loja não enxerga nem usa nada da primeira.
        $this->api($other['token'])->getJson('/api/v1/marketplace/products')->assertOk()->assertJsonCount(0, 'data');
        $this->api($other['token'])->getJson('/api/v1/marketplace/orders/1001')->assertNotFound();
        $this->api($other['token'])->postJson('/api/v1/marketplace/orders', $this->orderPayload($product, 1, '2002'))->assertStatus(422);
    }
}
