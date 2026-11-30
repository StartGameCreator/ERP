<?php

namespace Tests\Feature\MasterData;

use App\Modules\MasterData\Models\Person;
use App\Modules\MasterData\Models\Product;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** RLS dos cadastros em SQL direto, com papel restrito. */
class MasterDataRowLevelSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $a;

    private Tenant $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();
        foreach ([$this->a, $this->b] as $tenant) {
            Person::factory()->create(['tenant_id' => $tenant->id]);
            Product::factory()->create(['tenant_id' => $tenant->id]);
        }

        $role = 'erp_rls_md_'.Str::lower(Str::random(6));
        DB::statement("CREATE ROLE {$role} NOLOGIN NOSUPERUSER NOBYPASSRLS");
        DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO {$role}");
        DB::statement("SET LOCAL ROLE {$role}");
        DB::select("select set_config('app.tenant_id', ?, true), set_config('app.reseller_id', ?, true), set_config('app.is_platform', 'off', true)", [$this->a->id, $this->a->reseller_id]);
    }

    /** @return array<int, array{0: string}> */
    public static function tables(): array
    {
        return array_map(fn ($t) => [$t], ['units', 'payment_methods', 'payment_terms', 'price_tables', 'people', 'products']);
    }

    #[DataProvider('tables')]
    public function test_empresa_so_ve_os_proprios_registros(string $table): void
    {
        $this->assertSame([$this->a->id], DB::table($table)->distinct()->pluck('tenant_id')->all());
    }

    public function test_nao_grava_cadastro_em_outra_empresa(): void
    {
        $this->expectExceptionMessage('row-level security');

        DB::table('people')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->b->id, 'kind' => 'individual', 'name' => 'X', 'roles' => '["customer"]', 'active' => true]);
    }
}
