<?php

namespace Tests\Feature\Foundation;

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Identity\Models\Permission;
use App\Modules\Identity\Models\Role;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Brand;
use App\Modules\Tenants\Models\Domain;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_tabelas_da_fundacao_existem(): void
    {
        foreach (['users', 'user_profiles', 'resellers', 'tenants', 'branches', 'domains', 'brands',
            'roles', 'permissions', 'user_roles', 'role_permissions', 'audit_logs', 'personal_access_tokens', 'notifications'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Tabela ausente: {$table}");
        }
    }

    public function test_chaves_sao_uuid(): void
    {
        $type = fn (string $t, string $c) => DB::selectOne(
            'select data_type from information_schema.columns where table_name = ? and column_name = ?', [$t, $c]
        )->data_type;

        $this->assertSame('uuid', $type('users', 'id'));
        $this->assertSame('uuid', $type('tenants', 'id'));
        $this->assertSame('uuid', $type('personal_access_tokens', 'tokenable_id'));
    }

    public function test_relacionamentos(): void
    {
        $reseller = Reseller::create(['name' => 'Rev', 'slug' => 'rev']);
        $tenant = Tenant::create(['reseller_id' => $reseller->id, 'legal_name' => 'Empresa LTDA', 'tax_id' => '12345678000199']);
        $branch = Branch::create(['tenant_id' => $tenant->id, 'name' => 'Matriz', 'code' => '001', 'is_headquarters' => true]);
        $domain = Domain::create(['reseller_id' => $reseller->id, 'hostname' => 'APP.Rev.com.br', 'is_primary' => true]);
        $brand = Brand::create(['reseller_id' => $reseller->id, 'display_name' => 'Rev ERP', 'colors' => ['primary' => '#0067c0']]);
        $user = User::factory()->create(['reseller_id' => $reseller->id, 'tenant_id' => $tenant->id]);
        $user->profile()->create(['locale' => 'pt_BR']);
        $role = Role::create(['name' => 'Gerente', 'slug' => 'gerente', 'tenant_id' => $tenant->id]);
        $perm = Permission::create(['code' => 'x.view', 'module' => 'x']);
        $role->permissions()->attach($perm->id);
        $user->roles()->attach($role->id);

        $this->assertTrue($reseller->tenants->first()->is($tenant));
        $this->assertTrue($tenant->branches->first()->is($branch));
        $this->assertSame('app.rev.com.br', $domain->fresh()->hostname);
        $this->assertSame('#0067c0', $reseller->brand->colors['primary']);
        $this->assertTrue($tenant->users->first()->is($user));
        $this->assertSame('pt_BR', $user->profile->locale);
        $this->assertSame(['x.view'], $user->roles->first()->permissions->pluck('code')->all());
        $this->assertTrue($user->fresh()->hasPermission('x.view'));
        $this->assertFalse($user->fresh()->hasPermission('x.manage'));
    }

    public function test_integridade_referencial_impede_remover_revendedor_com_empresas(): void
    {
        $reseller = Reseller::create(['name' => 'Rev', 'slug' => 'rev']);
        Tenant::create(['reseller_id' => $reseller->id, 'legal_name' => 'Empresa']);

        $this->expectException(QueryException::class);
        $reseller->forceDelete();
    }

    public function test_cnpj_nao_duplica_no_mesmo_revendedor(): void
    {
        $reseller = Reseller::create(['name' => 'Rev', 'slug' => 'rev']);
        Tenant::create(['reseller_id' => $reseller->id, 'legal_name' => 'A', 'tax_id' => '111']);

        $this->expectException(QueryException::class);
        Tenant::create(['reseller_id' => $reseller->id, 'legal_name' => 'B', 'tax_id' => '111']);
    }

    public function test_modelos_geram_auditoria_sem_campos_sensiveis(): void
    {
        $reseller = Reseller::create(['name' => 'Rev', 'slug' => 'rev']);
        $tenant = Tenant::create(['reseller_id' => $reseller->id, 'legal_name' => 'Empresa']);
        $tenant->update(['trade_name' => 'Fantasia']);
        $user = User::factory()->create();

        $this->assertTrue(AuditLog::where('event', 'tenant.created')->where('auditable_id', $tenant->id)->exists());
        $upd = AuditLog::where('event', 'tenant.updated')->where('auditable_id', $tenant->id)->first();
        $this->assertSame('Fantasia', $upd->new_values['trade_name']);

        $created = AuditLog::where('event', 'user.created')->where('auditable_id', $user->id)->first();
        $this->assertArrayNotHasKey('password', $created->new_values);
        $this->assertArrayNotHasKey('remember_token', $created->new_values);
    }

    public function test_auditoria_e_imutavel_no_modelo_e_no_banco(): void
    {
        $log = AuditService::record('teste.evento');

        $log->event = 'alterado';
        $this->assertFalse($log->save());
        $this->assertFalse($log->delete());

        $this->expectException(QueryException::class);
        DB::table('audit_logs')->where('id', $log->id)->update(['event' => 'x']);
    }
}
