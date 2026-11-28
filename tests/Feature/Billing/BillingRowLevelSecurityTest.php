<?php

namespace Tests\Feature\Billing;

use App\Modules\Billing\Enums\BillingCycle;
use App\Modules\Billing\Models\Plan;
use App\Modules\Billing\Services\BillingService;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** RLS da cobrança em SQL direto, com papel restrito (como o erp_app). */
class BillingRowLevelSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Reseller $reseller;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $billing = app(BillingService::class);
        $this->reseller = Reseller::factory()->create();
        $this->tenant = Tenant::factory()->for($this->reseller)->create();
        $billing->subscribe(Plan::factory()->monthly()->create(['reseller_id' => null]), BillingCycle::Monthly, $this->reseller);
        $billing->subscribe(Plan::factory()->monthly()->create(['reseller_id' => $this->reseller->id]), BillingCycle::Monthly, $this->tenant);
        $other = Tenant::factory()->create();
        $billing->subscribe(Plan::factory()->monthly()->create(['reseller_id' => $other->reseller_id]), BillingCycle::Monthly, $other);

        $role = 'erp_rls_billing_'.Str::lower(Str::random(6));
        DB::statement("CREATE ROLE {$role} NOLOGIN NOSUPERUSER NOBYPASSRLS");
        DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO {$role}");
        DB::statement("SET LOCAL ROLE {$role}");
    }

    private function context(?string $tenant, ?string $reseller): void
    {
        DB::select(
            "select set_config('app.tenant_id', ?, true), set_config('app.reseller_id', ?, true), set_config('app.is_platform', 'off', true)",
            [(string) $tenant, (string) $reseller],
        );
    }

    public function test_revendedor_le_a_propria_fatura_e_as_das_suas_empresas_mas_nao_as_de_outro(): void
    {
        $this->context(null, $this->reseller->id);

        $this->assertSame(2, DB::table('invoices')->count());
        $this->assertSame(2, DB::table('subscriptions')->count());
    }

    public function test_revendedor_nao_altera_a_propria_assinatura_nem_da_baixa_na_propria_fatura(): void
    {
        $this->context(null, $this->reseller->id);

        $this->assertSame(0, DB::table('invoices')->whereNull('tenant_id')->update(['status' => 'paid']));
        $this->assertSame(0, DB::table('subscriptions')->whereNull('tenant_id')->update(['status' => 'active', 'amount_cents' => 1]));
        $this->assertSame(1, DB::table('invoices')->whereNotNull('tenant_id')->update(['status' => 'paid']));
    }

    public function test_empresa_le_so_as_suas_e_nao_altera_nada(): void
    {
        $this->context($this->tenant->id, $this->reseller->id);

        $this->assertSame([$this->tenant->id], DB::table('invoices')->pluck('tenant_id')->all());
        $this->assertSame(0, DB::table('invoices')->update(['status' => 'paid']));
        $this->assertSame(0, DB::table('plans')->update(['name' => 'Hack']));
    }

    public function test_empresa_ve_os_planos_do_seu_revendedor_e_nao_os_da_plataforma(): void
    {
        $this->context($this->tenant->id, $this->reseller->id);

        $this->assertSame([$this->reseller->id], DB::table('plans')->pluck('reseller_id')->unique()->values()->all());
    }
}
