<?php

namespace Tests\Feature\Food;

use App\Modules\MasterData\Models\Product;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** RLS da Food em SQL direto, com papel restrito: cada empresa vê só as próprias mesas, comandas, itens, opções e reservas. */
class FoodRowLevelSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $a;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([$this->a = Tenant::factory()->create(), Tenant::factory()->create()] as $tenant) {
            $branch = Branch::factory()->for($tenant)->create();
            $product = Product::factory()->create(['tenant_id' => $tenant->id]);
            $table = (string) Str::uuid();
            $tab = (string) Str::uuid();
            $group = (string) Str::uuid();
            DB::table('food_tables')->insert(['id' => $table, 'tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'number' => 1, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('food_tabs')->insert(['id' => $tab, 'tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'number' => 1, 'table_id' => $table, 'opened_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            DB::table('food_tab_items')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'tab_id' => $tab, 'product_id' => $product->id, 'description' => 'x',
                'quantity' => 1, 'unit_price_cents' => 100, 'station' => 'cozinha', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('product_modifier_groups')->insert(['id' => $group, 'tenant_id' => $tenant->id, 'product_id' => $product->id, 'name' => 'g', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('food_reservations')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name' => 'r', 'reserved_for' => now(),
                'created_at' => now(), 'updated_at' => now()]);
            DB::table('product_modifiers')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'group_id' => $group, 'name' => 'o', 'created_at' => now(), 'updated_at' => now()]);
        }
        $role = 'erp_rls_food_'.Str::lower(Str::random(6));
        DB::statement("CREATE ROLE {$role} NOLOGIN NOSUPERUSER NOBYPASSRLS");
        DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO {$role}");
        DB::statement("SET LOCAL ROLE {$role}");
        DB::select("select set_config('app.tenant_id', ?, true), set_config('app.reseller_id', ?, true), set_config('app.is_platform', 'off', true)", [$this->a->id, $this->a->reseller_id]);
    }

    /** @return array<int, array{0: string}> */
    public static function tables(): array
    {
        return array_map(fn ($t) => [$t], ['food_tables', 'food_tabs', 'food_tab_items', 'product_modifier_groups', 'product_modifiers', 'food_reservations']);
    }

    #[DataProvider('tables')]
    public function test_empresa_so_ve_os_proprios_registros(string $table): void
    {
        $this->assertSame([$this->a->id], DB::table($table)->distinct()->pluck('tenant_id')->all());
    }
}
