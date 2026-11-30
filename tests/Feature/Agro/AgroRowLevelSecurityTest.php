<?php

namespace Tests\Feature\Agro;

use App\Modules\MasterData\Models\Product;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** RLS do Agro em SQL direto, com papel restrito: cada empresa vê só as próprias fazendas, safras e operações. */
class AgroRowLevelSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $a;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([$this->a = Tenant::factory()->create(), Tenant::factory()->create()] as $tenant) {
            $branch = Branch::factory()->for($tenant)->create();
            $product = Product::factory()->create(['tenant_id' => $tenant->id]);
            [$farm, $field, $season, $planting, $operation] = [(string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid()];
            $base = ['tenant_id' => $tenant->id, 'created_at' => now(), 'updated_at' => now()];
            DB::table('agro_farms')->insert($base + ['id' => $farm, 'branch_id' => $branch->id, 'name' => 'f']);
            DB::table('agro_fields')->insert($base + ['id' => $field, 'farm_id' => $farm, 'name' => 't', 'area_ha' => 1]);
            DB::table('agro_seasons')->insert($base + ['id' => $season, 'farm_id' => $farm, 'product_id' => $product->id, 'name' => 's', 'crop' => 'soja', 'starts_on' => now()->toDateString()]);
            DB::table('agro_plantings')->insert($base + ['id' => $planting, 'season_id' => $season, 'field_id' => $field, 'area_ha' => 1]);
            DB::table('agro_operations')->insert($base + ['id' => $operation, 'planting_id' => $planting, 'kind' => 'other', 'performed_on' => now()->toDateString(), 'area_ha' => 1]);
            DB::table('agro_operation_inputs')->insert($base + ['id' => (string) Str::uuid(), 'operation_id' => $operation, 'product_id' => $product->id, 'quantity' => 1, 'unit_cost_cents' => 1]);
        }
        $role = 'erp_rls_agro_'.Str::lower(Str::random(6));
        DB::statement("CREATE ROLE {$role} NOLOGIN NOSUPERUSER NOBYPASSRLS");
        DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO {$role}");
        DB::statement("SET LOCAL ROLE {$role}");
        DB::select("select set_config('app.tenant_id', ?, true), set_config('app.reseller_id', ?, true), set_config('app.is_platform', 'off', true)", [$this->a->id, $this->a->reseller_id]);
    }

    /** @return array<int, array{0: string}> */
    public static function tables(): array
    {
        return array_map(fn ($t) => [$t], ['agro_farms', 'agro_fields', 'agro_seasons', 'agro_plantings', 'agro_operations', 'agro_operation_inputs']);
    }

    #[DataProvider('tables')]
    public function test_empresa_so_ve_os_proprios_registros(string $table): void
    {
        $this->assertSame([$this->a->id], DB::table($table)->distinct()->pluck('tenant_id')->all());
    }
}
