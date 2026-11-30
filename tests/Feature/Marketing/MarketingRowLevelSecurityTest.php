<?php

namespace Tests\Feature\Marketing;

use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** RLS de marketing_settings: a empresa vê só a própria linha; o revendedor, só a dele (não a das empresas nem a da plataforma). */
class MarketingRowLevelSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_cada_nivel_ve_so_a_propria_configuracao(): void
    {
        $reseller = Reseller::factory()->create();
        $tenant = Tenant::factory()->create(['reseller_id' => $reseller->id]);
        $other = Tenant::factory()->create();
        $row = fn (?string $r, ?string $t) => DB::table('marketing_settings')->insert(['id' => (string) Str::uuid(), 'reseller_id' => $r, 'tenant_id' => $t, 'tags' => '{}', 'verifications' => '{}', 'consent' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $row(null, null);
        $row($reseller->id, null);
        $row(null, $tenant->id);
        $row(null, $other->id);

        $role = 'erp_rls_mkt_'.Str::lower(Str::random(6));
        DB::statement("CREATE ROLE {$role} NOLOGIN NOSUPERUSER NOBYPASSRLS");
        DB::statement("GRANT SELECT ON marketing_settings TO {$role}");
        DB::statement("SET LOCAL ROLE {$role}");
        $as = function (?string $tenantId, ?string $resellerId) {
            DB::select("select set_config('app.tenant_id', ?, true), set_config('app.reseller_id', ?, true), set_config('app.is_platform', 'off', true)", [(string) $tenantId, (string) $resellerId]);

            return DB::table('marketing_settings')->get()->map(fn ($r) => [$r->reseller_id, $r->tenant_id])->all();
        };
        $this->assertSame([[null, $tenant->id]], $as($tenant->id, $reseller->id));
        $this->assertSame([[$reseller->id, null]], $as(null, $reseller->id));
        $this->assertSame([], $as(null, null));
    }
}
