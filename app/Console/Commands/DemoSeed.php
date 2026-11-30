<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Modules\Agenda\Models\Professional;
use App\Modules\Agenda\Models\ProfessionalService;
use App\Modules\Agenda\Models\WorkingHour;
use App\Modules\Agro\Models\Farm;
use App\Modules\Agro\Models\Field;
use App\Modules\Agro\Models\Season;
use App\Modules\Clinic\Models\Patient;
use App\Modules\Food\Models\FoodTable;
use App\Modules\Identity\Models\Role;
use App\Modules\Inventory\Services\StockService;
use App\Modules\MasterData\Models\Person;
use App\Modules\MasterData\Models\Product;
use App\Modules\MasterData\Models\Unit;
use App\Modules\Pet\Models\Pet;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ambiente de demonstração/homologação (Fase 19): revendedor e empresa "Demonstração" com todos os módulos, usuários
 * por papel e dados de exemplo em cada módulo. Idempotente: rodar de novo não duplica. A senha vem de --password ou é
 * gerada e mostrada UMA vez (não é gravada em lugar nenhum além do hash).
 */
class DemoSeed extends Command
{
    protected $signature = 'erp:demo:seed {--password= : senha dos usuários de demonstração (10+ caracteres, maiúscula, minúscula e número)}';

    protected $description = 'Cria (ou completa) o ambiente de demonstração com todos os módulos';

    public const RESELLER_SLUG = 'demonstracao';

    /** e-mail => [nome, papel de sistema] */
    public const USERS = [
        'revenda.demo@example.com' => ['Revenda Demonstração', 'reseller_admin'],
        'admin.demo@example.com' => ['Administrador Demonstração', 'tenant_admin'],
        'gerente.demo@example.com' => ['Gerente Demonstração', 'manager'],
        'caixa.demo@example.com' => ['Caixa Demonstração', 'employee'],
        'saude.demo@example.com' => ['Dra. Demonstração', 'health_professional'],
    ];

    public function handle(StockService $stock): int
    {
        $password = (string) ($this->option('password') ?: Str::password(16, symbols: false).'Aa1');
        if (strlen($password) < 10 || ! preg_match('/[a-z]/', $password) || ! preg_match('/[A-Z]/', $password) || ! preg_match('/\d/', $password)) {
            $this->error('A senha precisa de 10+ caracteres, com maiúscula, minúscula e número.');

            return self::FAILURE;
        }

        [$reseller, $tenant, $branch] = DB::transaction(function () use ($password, $stock) {
            $reseller = Reseller::query()->firstOrCreate(['slug' => self::RESELLER_SLUG], ['name' => 'Revenda Demonstração', 'status' => 'active', 'uf' => 'SP', 'contact_email' => 'revenda.demo@example.com']);
            if (! $reseller->brand()->exists()) {
                $reseller->brand()->create(['display_name' => $reseller->name]);
            }
            $tenant = Tenant::query()->firstOrCreate(['reseller_id' => $reseller->id, 'tax_id' => '11222333000181'],
                ['legal_name' => 'Loja Demonstração LTDA', 'trade_name' => 'Loja Demonstração', 'status' => 'active', 'timezone' => 'America/Sao_Paulo', 'max_users' => 20, 'max_branches' => 5]);
            $tenant->forceFill(['modules' => array_keys(config('erp.modules'))])->save();
            $branch = Branch::query()->firstOrCreate(['tenant_id' => $tenant->id, 'code' => 'F01'], ['name' => 'Matriz', 'is_headquarters' => true, 'status' => 'active',
                'uf' => 'SP', 'cnpj' => '11222333000181', 'address' => ['street' => 'Rua da Demonstração', 'number' => '100', 'district' => 'Centro', 'city' => 'São Paulo', 'state' => 'SP', 'zip' => '01001000']]);

            foreach (self::USERS as $email => [$name, $roleSlug]) {
                $user = User::withTrashed()->firstOrNew(['email' => $email]);
                $user->fill(['name' => $name, 'password' => $password, 'status' => 'active']);
                $user->forceFill(['reseller_id' => $reseller->id, 'tenant_id' => $roleSlug === 'reseller_admin' ? null : $tenant->id, 'email_verified_at' => now(), 'deleted_at' => null])->save();
                $role = Role::query()->where('slug', $roleSlug)->whereNull('tenant_id')->whereNull('reseller_id')->first();
                if ($role) {
                    $user->roles()->syncWithoutDetaching([$role->id]);
                }
            }
            $this->catalog($tenant, $branch, $stock);

            return [$reseller, $tenant, $branch];
        });

        $this->info("Demonstração pronta: revendedor \"{$reseller->name}\", empresa \"{$tenant->trade_name}\" (filial {$branch->name}) com todos os módulos.");
        $this->table(['E-mail', 'Papel'], collect(self::USERS)->map(fn ($u, $email) => [$email, $u[1]])->values()->all());
        if (! $this->option('password')) {
            $this->warn("Senha gerada (anote agora; não será mostrada de novo): {$password}");
        }

        return self::SUCCESS;
    }

    /** Dados de exemplo de cada módulo (só cria o que ainda não existe). */
    private function catalog(Tenant $tenant, Branch $branch, StockService $stock): void
    {
        $unit = fn (string $code) => Unit::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('code', $code)->value('id');
        $product = function (string $code, string $name, string $type, int $price, int $cost = 0, ?string $unitCode = 'UN', array $extra = []) use ($tenant, $unit) {
            return Product::withoutGlobalScopes()->firstOrCreate(['tenant_id' => $tenant->id, 'code' => $code],
                ['name' => $name, 'type' => $type, 'unit_id' => $unit($unitCode), 'price_cents' => $price, 'cost_cents' => $cost, 'active' => true, 'ncm' => $type === 'product' ? '19059090' : null] + $extra);
        };
        $goods = [
            $product('PAO', 'Pão francês', 'product', 15_90, 6_00, 'KG'), $product('BOLO', 'Bolo de cenoura', 'product', 30_00, 12_00),
            $product('CAFE', 'Café expresso', 'product', 6_00, 1_50, 'UN', ['kitchen_station' => 'bar']), $product('XB', 'X-Burguer', 'product', 28_00, 11_00),
            $product('RACAO', 'Ração premium 1 kg', 'product', 45_00, 25_00), $product('ADUBO', 'Adubo NPK', 'product', 3_00, 2_00, 'KG'),
            $product('SOJA', 'Soja em grão (saca 60 kg)', 'product', 130_00, 0),
        ];
        foreach ($goods as $p) {
            if ($p->wasRecentlyCreated && ! in_array($p->code, ['SOJA'], true)) {
                $stock->move($p, $branch->id, 'in', 'adjustment', $p->code === 'ADUBO' ? '5000' : '100', $p->cost_cents, null, 'Saldo inicial (demonstração)');
            }
        }
        $cut = $product('CORTE', 'Corte de cabelo', 'service', 40_00, 0, 'UN', ['duration_minutes' => 30]);
        $visit = $product('CONSULTA', 'Consulta', 'service', 200_00, 0, 'UN', ['duration_minutes' => 30]);
        $bath = $product('BANHO', 'Banho e tosa', 'service', 60_00, 0, 'UN', ['duration_minutes' => 60]);

        $customer = Person::withoutGlobalScopes()->firstOrCreate(['tenant_id' => $tenant->id, 'document' => '52998224725'],
            ['kind' => 'individual', 'name' => 'Maria Cliente Demonstração', 'roles' => ['customer'], 'phone' => '11999990000', 'email' => 'maria.demo@example.com', 'ie_indicator' => 9, 'final_consumer' => true, 'active' => true]);

        foreach (range(1, 8) as $n) {
            FoodTable::withoutGlobalScopes()->firstOrCreate(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'number' => $n], ['seats' => 4, 'active' => true]);
        }
        $pro = Professional::withoutGlobalScopes()->firstOrCreate(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name' => 'Ana Profissional'], ['color' => '#2563eb', 'active' => true, 'online' => true]);
        if ($pro->wasRecentlyCreated) {
            foreach (range(1, 6) as $weekday) {
                WorkingHour::create(['tenant_id' => $tenant->id, 'professional_id' => $pro->id, 'weekday' => $weekday, 'starts' => '09:00', 'ends' => '18:00']);
            }
        }
        foreach ([$cut, $visit, $bath] as $service) {
            ProfessionalService::withoutGlobalScopes()->firstOrCreate(['tenant_id' => $tenant->id, 'professional_id' => $pro->id, 'product_id' => $service->id]);
        }
        Patient::withoutGlobalScopes()->firstOrCreate(['tenant_id' => $tenant->id, 'person_id' => $customer->id], ['sex' => 'female', 'birth_date' => '1985-03-10']);
        Pet::withoutGlobalScopes()->firstOrCreate(['tenant_id' => $tenant->id, 'tutor_id' => $customer->id, 'name' => 'Rex'], ['species' => 'dog', 'breed' => 'SRD', 'sex' => 'male', 'size' => 'medium']);
        $farm = Farm::withoutGlobalScopes()->firstOrCreate(['tenant_id' => $tenant->id, 'name' => 'Fazenda Demonstração'], ['branch_id' => $branch->id, 'area_ha' => 300, 'uf' => 'GO', 'active' => true]);
        foreach ([['T1', 100], ['T2', 80]] as [$name, $area]) {
            Field::withoutGlobalScopes()->firstOrCreate(['tenant_id' => $tenant->id, 'farm_id' => $farm->id, 'name' => $name], ['area_ha' => $area, 'active' => true]);
        }
        Season::withoutGlobalScopes()->firstOrCreate(['tenant_id' => $tenant->id, 'farm_id' => $farm->id, 'name' => 'Soja 2026/27'],
            ['product_id' => $goods[6]->id, 'crop' => 'soja', 'starts_on' => now()->startOfYear()->toDateString(), 'target_yield' => 60, 'status' => 'active']);
    }
}
