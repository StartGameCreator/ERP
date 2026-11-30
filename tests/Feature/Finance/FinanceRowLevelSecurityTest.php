<?php

namespace Tests\Feature\Finance;

use App\Modules\Finance\Models\Title;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** RLS do financeiro em SQL direto, com papel restrito. */
class FinanceRowLevelSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $a;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([$this->a = Tenant::factory()->create(), Tenant::factory()->create()] as $tenant) {
            Title::withoutGlobalScopes()->create(['tenant_id' => $tenant->id, 'kind' => 'receivable', 'number' => 1, 'description' => 'x', 'issue_date' => now(), 'due_date' => now(), 'amount_cents' => 100]);
        }
        $role = 'erp_rls_fin_'.Str::lower(Str::random(6));
        DB::statement("CREATE ROLE {$role} NOLOGIN NOSUPERUSER NOBYPASSRLS");
        DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO {$role}");
        DB::statement("SET LOCAL ROLE {$role}");
        DB::select("select set_config('app.tenant_id', ?, true), set_config('app.reseller_id', ?, true), set_config('app.is_platform', 'off', true)", [$this->a->id, $this->a->reseller_id]);
    }

    /** @return array<int, array{0: string}> */
    public static function tables(): array
    {
        return array_map(fn ($t) => [$t], ['titles', 'financial_categories', 'financial_accounts']);
    }

    #[DataProvider('tables')]
    public function test_empresa_so_ve_os_proprios_registros(string $table): void
    {
        $this->assertSame([$this->a->id], DB::table($table)->distinct()->pluck('tenant_id')->all());
    }
}
