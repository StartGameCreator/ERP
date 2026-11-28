<?php

namespace Database\Seeders;

use App\Modules\Identity\Models\Permission;
use App\Modules\Identity\Models\Role;
use Illuminate\Database\Seeder;

/** Permissões e papéis de sistema. Idempotente: pode rodar várias vezes. */
class RolesAndPermissionsSeeder extends Seeder
{
    private const PERMISSIONS = [
        'platform' => ['platform.manage' => 'Administrar a plataforma'],
        'resellers' => ['resellers.view' => 'Ver revendedores', 'resellers.manage' => 'Gerenciar revendedores'],
        'tenants' => ['tenants.view' => 'Ver empresas', 'tenants.manage' => 'Gerenciar empresas'],
        'branches' => ['branches.view' => 'Ver filiais', 'branches.manage' => 'Gerenciar filiais'],
        'users' => ['users.view' => 'Ver usuários', 'users.manage' => 'Gerenciar usuários'],
        'roles' => ['roles.manage' => 'Gerenciar papéis e permissões'],
        'audit' => ['audit.view' => 'Ver auditoria'],
        'settings' => ['settings.manage' => 'Gerenciar configurações'],
        'brand' => ['brand.manage' => 'Gerenciar marca (White Label)'],
        'billing' => ['billing.view' => 'Ver a própria assinatura e faturas', 'billing.manage' => 'Vender planos, assinaturas e dar baixa em faturas'],
    ];

    private const ROLES = [
        'platform_admin' => ['Administrador da plataforma', 'platform', ['*']],
        'reseller_admin' => ['Administrador do revendedor', 'reseller',
            ['resellers.view', 'tenants.view', 'tenants.manage', 'branches.view', 'branches.manage', 'users.view', 'users.manage', 'roles.manage', 'audit.view', 'settings.manage', 'brand.manage', 'billing.view', 'billing.manage']],
        'tenant_admin' => ['Administrador da empresa', 'tenant',
            ['tenants.view', 'branches.view', 'branches.manage', 'users.view', 'users.manage', 'roles.manage', 'audit.view', 'settings.manage', 'billing.view']],
        'manager' => ['Gerente', 'tenant', ['tenants.view', 'branches.view', 'users.view', 'audit.view']],
        'employee' => ['Funcionário', 'tenant', []],
    ];

    public function run(): void
    {
        $all = [];
        foreach (self::PERMISSIONS as $module => $perms) {
            foreach ($perms as $code => $description) {
                $all[$code] = Permission::firstOrCreate(['code' => $code], ['module' => $module, 'description' => $description]);
            }
        }

        foreach (self::ROLES as $slug => [$name, $scope, $codes]) {
            $role = Role::firstOrCreate(
                ['slug' => $slug, 'tenant_id' => null, 'reseller_id' => null],
                ['name' => $name, 'scope' => $scope, 'is_system' => true]
            );
            $ids = $codes === ['*']
                ? collect($all)->pluck('id')->all()
                : collect($codes)->map(fn ($c) => $all[$c]->id)->all();
            $role->permissions()->sync($ids);
        }
    }
}
