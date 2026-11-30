<?php

namespace Tests\Feature\Payments;

use App\Modules\Tenants\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * RLS do HUB de pagamentos em SQL direto, com papel restrito: a empresa vê só a própria conta e as próprias
 * cobranças, mais as cobranças em que ela é a cliente (fatura do revendedor) — essas só para ler.
 */
class PaymentsRowLevelSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $a;

    private string $invoiceCharge;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = Tenant::factory()->create();
        $b = Tenant::factory()->create();
        $account = fn (?string $tenant, ?string $reseller) => tap((string) Str::uuid(), fn ($id) => DB::table('payment_accounts')->insert(['id' => $id, 'tenant_id' => $tenant,
            'reseller_id' => $reseller, 'provider' => 'mercadopago', 'methods' => '["pix"]', 'created_at' => now(), 'updated_at' => now()]));
        $charge = fn (string $accountId, ?string $tenant, ?string $reseller, ?string $customer) => tap((string) Str::uuid(), fn ($id) => DB::table('payment_charges')->insert(['id' => $id,
            'tenant_id' => $tenant, 'reseller_id' => $reseller, 'account_id' => $accountId, 'payable_type' => 'title', 'payable_id' => (string) Str::uuid(),
            'customer_tenant_id' => $customer, 'method' => 'pix', 'amount_cents' => 100, 'created_at' => now(), 'updated_at' => now()]));
        $charge($account($this->a->id, null), $this->a->id, null, null);
        $charge($account($b->id, null), $b->id, null, null);
        // Fatura do revendedor de B cobrando a empresa A (A é a cliente).
        $this->invoiceCharge = $charge($account(null, $b->reseller_id), null, $b->reseller_id, $this->a->id);

        $role = 'erp_rls_pay_'.Str::lower(Str::random(6));
        DB::statement("CREATE ROLE {$role} NOLOGIN NOSUPERUSER NOBYPASSRLS");
        DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO {$role}");
        DB::statement("SET LOCAL ROLE {$role}");
        DB::select("select set_config('app.tenant_id', ?, true), set_config('app.reseller_id', ?, true), set_config('app.is_platform', 'off', true)", [$this->a->id, $this->a->reseller_id]);
    }

    public function test_empresa_ve_a_propria_conta_e_cobrancas_e_as_que_ela_paga(): void
    {
        $this->assertSame([$this->a->id], DB::table('payment_accounts')->pluck('tenant_id')->all());
        $this->assertCount(2, DB::table('payment_charges')->get());
        $this->assertSame(1, DB::table('payment_charges')->where('customer_tenant_id', $this->a->id)->count());
    }

    public function test_cliente_nao_altera_a_cobranca_que_paga(): void
    {
        $this->assertSame(0, DB::table('payment_charges')->where('id', $this->invoiceCharge)->update(['status' => 'paid']));
    }

    public function test_nao_cria_cobranca_em_nome_de_outro(): void
    {
        $this->expectException(QueryException::class);
        DB::table('payment_charges')->insert(['id' => (string) Str::uuid(), 'tenant_id' => (string) Tenant::query()->where('id', '!=', $this->a->id)->value('id'),
            'account_id' => (string) DB::table('payment_accounts')->value('id'), 'payable_type' => 'title', 'payable_id' => (string) Str::uuid(), 'method' => 'pix', 'amount_cents' => 1,
            'created_at' => now(), 'updated_at' => now()]);
    }
}
