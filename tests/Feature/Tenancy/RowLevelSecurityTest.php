<?php

namespace Tests\Feature\Tenancy;

use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Domain;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Segunda camada de isolamento: as políticas de RLS do PostgreSQL valem mesmo para SQL direto,
 * sem os escopos do Eloquent. O teste assume um papel restrito (como o erp_app em produção)
 * dentro da transação do teste — tudo é desfeito ao final.
 */
class RowLevelSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenantA;

    private Tenant $tenantB;

    private Tenant $tenantOtherReseller;

    protected function setUp(): void
    {
        parent::setUp();
        $reseller = Reseller::factory()->create();
        $this->tenantA = Tenant::factory()->for($reseller)->create();
        $this->tenantB = Tenant::factory()->for($reseller)->create();
        $this->tenantOtherReseller = Tenant::factory()->create();
        foreach ([$this->tenantA, $this->tenantB, $this->tenantOtherReseller] as $tenant) {
            Branch::factory()->for($tenant)->create();
        }

        $role = 'erp_rls_probe_'.Str::lower(Str::random(6));
        DB::statement("CREATE ROLE {$role} NOLOGIN NOSUPERUSER NOBYPASSRLS");
        DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO {$role}");
        DB::statement("SET LOCAL ROLE {$role}");
    }

    public function test_sem_contexto_nenhuma_empresa_ou_filial_e_visivel(): void
    {
        $this->context();

        $this->assertSame(0, $this->visibleRows('tenants'));
        $this->assertSame(0, $this->visibleRows('branches'));
        $this->assertSame(0, $this->visibleRows('resellers'));
    }

    public function test_contexto_de_empresa_ve_apenas_a_propria_empresa_e_filiais(): void
    {
        $this->context(tenant: $this->tenantA->id, reseller: $this->tenantA->reseller_id);

        $this->assertSame([$this->tenantA->id], $this->ids('tenants'));
        $this->assertSame([$this->tenantA->id], DB::table('branches')->pluck('tenant_id')->all());
    }

    public function test_contexto_de_revendedor_ve_as_empresas_dele_e_nenhuma_de_outro(): void
    {
        $this->context(reseller: $this->tenantA->reseller_id);

        $this->assertEqualsCanonicalizing([$this->tenantA->id, $this->tenantB->id], $this->ids('tenants'));
        $this->assertSame(2, $this->visibleRows('branches'));
    }

    public function test_contexto_de_plataforma_ve_tudo(): void
    {
        $this->context(platform: true);

        $this->assertSame(3, $this->visibleRows('tenants'));
        $this->assertSame(3, $this->visibleRows('branches'));
    }

    public function test_banco_recusa_gravar_filial_em_outra_empresa(): void
    {
        $this->context(tenant: $this->tenantA->id, reseller: $this->tenantA->reseller_id);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('row-level security');

        DB::table('branches')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenantB->id, 'name' => 'Invasora', 'code' => 'INV',
            'is_headquarters' => false, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_banco_nao_altera_filial_de_outra_empresa(): void
    {
        $this->context(tenant: $this->tenantA->id, reseller: $this->tenantA->reseller_id);

        $affected = DB::table('branches')->where('tenant_id', $this->tenantB->id)->update(['name' => 'Alterada']);

        $this->assertSame(0, $affected);
    }

    public function test_dominio_verificado_e_resolvido_sem_expor_a_tabela_de_revendedores(): void
    {
        $domain = Domain::factory()->for($this->tenantA->reseller)->create(['hostname' => 'loja.example.com']);
        Domain::factory()->unverified()->create(['hostname' => 'pendente.example.com']);
        $this->context();

        $this->assertSame($domain->reseller_id, DB::selectOne('select erp_resolve_domain(?) as id', ['LOJA.example.com'])->id);
        $this->assertNull(DB::selectOne('select erp_resolve_domain(?) as id', ['pendente.example.com'])->id);
        $this->assertSame(0, $this->visibleRows('resellers'));
    }

    public function test_auditoria_aceita_gravacao_sem_contexto_mas_so_mostra_a_da_propria_empresa(): void
    {
        $this->context();
        foreach ([$this->tenantA, $this->tenantB] as $tenant) {
            DB::table('audit_logs')->insert(['id' => (string) Str::uuid(), 'event' => 'teste.rls', 'tenant_id' => $tenant->id]);
        }

        $this->context(tenant: $this->tenantA->id, reseller: $this->tenantA->reseller_id);

        $this->assertSame([$this->tenantA->id], DB::table('audit_logs')->where('event', 'teste.rls')->pluck('tenant_id')->all());
    }

    private function context(?string $tenant = null, ?string $reseller = null, bool $platform = false): void
    {
        DB::select(
            "select set_config('app.tenant_id', ?, true), set_config('app.reseller_id', ?, true), set_config('app.is_platform', ?, true)",
            [(string) $tenant, (string) $reseller, $platform ? 'on' : 'off'],
        );
    }

    private function visibleRows(string $table): int
    {
        return DB::table($table)->count();
    }

    /** @return array<int,string> */
    private function ids(string $table): array
    {
        return DB::table($table)->pluck('id')->all();
    }
}
