<?php

namespace Tests\Feature\Platform;

use App\Console\Commands\DemoSeed;
use App\Models\User;
use App\Modules\MasterData\Models\Product;
use App\Modules\Tenants\Models\Tenant;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** erp:demo:seed cria o ambiente de demonstração completo, é idempotente e os usuários conseguem entrar. */
class DemoSeedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_cria_tudo_uma_vez_e_os_usuarios_entram(): void
    {
        $this->artisan('erp:demo:seed', ['--password' => 'Demonstracao123'])->assertSuccessful();
        $this->artisan('erp:demo:seed', ['--password' => 'Demonstracao123'])->assertSuccessful(); // de novo: não duplica

        $tenant = Tenant::withoutGlobalScopes()->where('tax_id', '11222333000181')->sole();
        $this->assertEqualsCanonicalizing(array_keys(config('erp.modules')), $tenant->modules);
        $this->assertSame(1, Product::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('code', 'BOLO')->count());
        $this->assertSame(count(DemoSeed::USERS), User::query()->whereIn('email', array_keys(DemoSeed::USERS))->count());

        $this->postJson('/api/v1/auth/token', ['email' => 'caixa.demo@example.com', 'password' => 'Demonstracao123', 'device_name' => 'teste'])->assertCreated();
        $this->assertTrue(User::query()->where('email', 'saude.demo@example.com')->sole()->hasPermission('clinic.records'));
    }

    public function test_recusa_senha_fraca(): void
    {
        $this->artisan('erp:demo:seed', ['--password' => 'fraca'])->assertFailed();
        $this->assertSame(0, Tenant::withoutGlobalScopes()->count());
    }
}
