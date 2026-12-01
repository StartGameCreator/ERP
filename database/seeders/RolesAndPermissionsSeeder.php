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
        'system' => ['system.monitor' => 'Ver saúde do sistema, containers e logs'],
        'settings' => ['settings.manage' => 'Gerenciar configurações'],
        'brand' => ['brand.manage' => 'Gerenciar marca (White Label)'],
        'people' => ['people.view' => 'Ver pessoas (clientes, fornecedores)', 'people.manage' => 'Cadastrar pessoas e importar'],
        'products' => ['products.view' => 'Ver produtos, serviços e preços', 'products.manage' => 'Cadastrar produtos, categorias, unidades e preços'],
        'stock' => ['stock.view' => 'Ver estoque e movimentos', 'stock.manage' => 'Ajustar estoque, inventário e transferências'],
        'sales' => ['sales.view' => 'Ver orçamentos e pedidos de venda', 'sales.manage' => 'Criar, confirmar, faturar e devolver vendas'],
        'purchases' => ['purchases.view' => 'Ver pedidos de compra', 'purchases.manage' => 'Criar, receber e devolver compras'],
        'finance' => ['finance.view' => 'Ver financeiro (títulos, contas, fluxo de caixa)', 'finance.manage' => 'Lançar, baixar, estornar e conciliar'],
        'fiscal' => ['fiscal.view' => 'Ver regime tributário e dados fiscais', 'fiscal.manage' => 'Definir regime tributário, regras fiscais e emissor', 'fiscal.issue' => 'Emitir, cancelar e corrigir notas fiscais'],
        'pos' => ['pos.sell' => 'Vender no PDV (frente de caixa)'],
        'cash' => ['cash.operate' => 'Abrir e fechar o caixa'],
        'clinic' => ['clinic.patients' => 'Cadastrar e ver pacientes (ficha, sem dados de saúde)', 'clinic.records' => 'Ver e registrar prontuário e dados de saúde (profissional de saúde)',
            'clinic.billing' => 'Convênios: operadoras, tabela de preços, guias e lotes'],
        'pet' => ['pet.manage' => 'Cadastrar pets e tutores; banho e tosa', 'pet.records' => 'Prontuário veterinário, vacinas e receitas (veterinário)'],
        'agro' => ['agro.manage' => 'Fazendas, safras e caderno de campo (Agro)'],
        'agenda' => ['agenda.book' => 'Agendar e atender (agenda)', 'agenda.manage' => 'Configurar profissionais, expediente e serviços da agenda'],
        'billing' => ['billing.view' => 'Ver a própria assinatura e faturas', 'billing.manage' => 'Vender planos, assinaturas e dar baixa em faturas'],
        'marketplace' => ['marketplace.integrate' => 'Integração com o marketplace (só o usuário técnico)'],
    ];

    private const ROLES = [
        'platform_admin' => ['Administrador da plataforma', 'platform', ['*']],
        'reseller_admin' => ['Administrador do revendedor', 'reseller',
            ['resellers.view', 'tenants.view', 'tenants.manage', 'branches.view', 'branches.manage', 'users.view', 'users.manage', 'roles.manage', 'audit.view', 'settings.manage', 'brand.manage', 'billing.view', 'billing.manage']],
        'tenant_admin' => ['Administrador da empresa', 'tenant',
            ['tenants.view', 'branches.view', 'branches.manage', 'users.view', 'users.manage', 'roles.manage', 'audit.view', 'settings.manage', 'billing.view', 'people.view', 'people.manage', 'products.view', 'products.manage', 'stock.view', 'stock.manage', 'sales.view', 'sales.manage', 'purchases.view', 'purchases.manage', 'finance.view', 'finance.manage', 'cash.operate', 'fiscal.view', 'fiscal.manage', 'fiscal.issue', 'pos.sell', 'agenda.book', 'agenda.manage', 'clinic.patients', 'clinic.records', 'clinic.billing', 'pet.manage', 'pet.records', 'agro.manage']],
        'manager' => ['Gerente', 'tenant', ['tenants.view', 'branches.view', 'users.view', 'audit.view', 'people.view', 'people.manage', 'products.view', 'products.manage', 'stock.view', 'stock.manage', 'sales.view', 'sales.manage', 'purchases.view', 'purchases.manage', 'finance.view', 'finance.manage', 'cash.operate', 'fiscal.view', 'fiscal.issue', 'pos.sell', 'agenda.book', 'agenda.manage', 'clinic.patients', 'clinic.billing', 'pet.manage', 'agro.manage']],
        'employee' => ['Funcionário', 'tenant', ['branches.view', 'people.view', 'products.view', 'stock.view', 'sales.view', 'sales.manage', 'purchases.view', 'cash.operate', 'pos.sell', 'agenda.book', 'clinic.patients', 'pet.manage', 'agro.manage']],
        // Atende e registra no prontuário; não mexe em financeiro, estoque nem configurações.
        'health_professional' => ['Profissional de saúde', 'tenant', ['branches.view', 'people.view', 'agenda.book', 'clinic.patients', 'clinic.records', 'pet.manage', 'pet.records']],
        // Usuário técnico da integração com o marketplace (criado no provisionamento; não é para pessoas).
        'marketplace_integration' => ['Integração do marketplace', 'tenant', ['marketplace.integrate']],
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
