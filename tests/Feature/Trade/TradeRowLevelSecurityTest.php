<?php

namespace Tests\Feature\Trade;

use App\Modules\MasterData\Models\Person;
use App\Modules\MasterData\Models\Product;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Tenant;
use App\Modules\Trade\Services\SalesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** RLS de estoque e documentos comerciais em SQL direto, com papel restrito. */
class TradeRowLevelSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $a;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([$this->a = Tenant::factory()->create(), Tenant::factory()->create()] as $tenant) {
            $branch = Branch::factory()->for($tenant)->create();
            $customer = Person::factory()->create(['tenant_id' => $tenant->id]);
            $product = Product::factory()->create(['tenant_id' => $tenant->id]);
            app(SalesService::class)->saveDraft(null, ['tenant_id' => $tenant->id, 'type' => 'order', 'branch_id' => $branch->id, 'customer_id' => $customer->id, 'items' => [['product_id' => $product->id, 'quantity' => '1']]]);
            DB::table('document_sequences')->updateOrInsert(['tenant_id' => $tenant->id, 'key' => 'x'], ['last_number' => 1]);
        }

        $role = 'erp_rls_trade_'.Str::lower(Str::random(6));
        DB::statement("CREATE ROLE {$role} NOLOGIN NOSUPERUSER NOBYPASSRLS");
        DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO {$role}");
        DB::statement("SET LOCAL ROLE {$role}");
        DB::select("select set_config('app.tenant_id', ?, true), set_config('app.reseller_id', ?, true), set_config('app.is_platform', 'off', true)", [$this->a->id, $this->a->reseller_id]);
    }

    /** @return array<int, array{0: string}> */
    public static function tables(): array
    {
        return array_map(fn ($t) => [$t], ['sales_orders', 'sales_order_items', 'document_sequences']);
    }

    #[DataProvider('tables')]
    public function test_empresa_so_ve_os_proprios_registros(string $table): void
    {
        $this->assertSame([$this->a->id], DB::table($table)->distinct()->pluck('tenant_id')->all());
    }
}
