<?php

namespace Tests\Feature\Security;

use App\Models\User;
use App\Modules\Identity\Models\Permission;
use App\Modules\MasterData\Models\Person;
use App\Modules\MasterData\Models\Product;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Support\Str;
use Tests\Concerns\TenancyHelpers;
use Tests\TestCase;

/**
 * Política de segurança da API (transversal de testes de segurança):
 * - só as rotas desta lista funcionam sem login; qualquer outra nova exige login por padrão;
 * - toda rota com login exige uma permissão, salvo as da própria conta e as tabelas de referência;
 * - uma empresa não enxerga registros de outra pelo id (IDOR), em todos os módulos.
 */
class SecurityPolicyTest extends TestCase
{
    use RefreshDatabase, TenancyHelpers;

    private const PUBLIC = [
        'GET api/v1/health', 'GET api/v1/brand', 'POST api/v1/auth/login', 'POST api/v1/auth/token', 'POST api/v1/auth/forgot-password',
        'POST api/v1/auth/reset-password', 'POST api/v1/auth/invitation/accept', 'GET api/v1/auth/email/verify/{id}/{hash}',
        'POST api/v1/webhooks/payments/{provider}/{account}', 'GET api/v1/public/agenda/{slug}', 'GET api/v1/public/agenda/{slug}/slots',
        'POST api/v1/public/agenda/{slug}/appointments', 'GET api/v1/public/agenda/bookings/{token}', 'POST api/v1/public/agenda/bookings/{token}/cancel',
        'GET api/v1/public/marketing',
        // Integração com o marketplace: servidor→servidor com chave própria (X-Marketplace-Key) e arquivos da nota por link assinado.
        'POST api/v1/marketplace/provision', 'GET api/v1/marketplace/documents/{tenant}/{id}/{format}',
    ];

    /** Com login, sem permissão específica: a própria conta e tabelas públicas de referência. */
    private const OWN_ACCOUNT = [
        'GET api/v1/me', 'PATCH api/v1/me/profile', 'PUT api/v1/me/password', 'GET api/v1/me/notifications', 'POST api/v1/me/notifications/read-all',
        'POST api/v1/me/notifications/{id}/read', 'POST api/v1/auth/logout', 'POST api/v1/auth/email/resend', 'POST api/v1/auth/mfa/setup',
        'POST api/v1/auth/mfa/confirm', 'POST api/v1/auth/mfa/disable', 'GET api/v1/auth/sessions', 'DELETE api/v1/auth/sessions',
        'DELETE api/v1/auth/sessions/{ref}', 'GET api/v1/auth/devices', 'DELETE api/v1/auth/devices', 'DELETE api/v1/auth/devices/{id}',
        'GET api/v1/fiscal/reference/cfops', 'GET api/v1/fiscal/reference/csts', 'GET api/v1/fiscal/reference/icms-rate', 'GET api/v1/fiscal/reference/imports',
        'GET api/v1/fiscal/reference/municipalities', 'GET api/v1/fiscal/reference/ncms', 'GET api/v1/imports/{entity}/template',
    ];

    /** @return list<array{0: string, 1: Route}> */
    private function apiRoutes(): array
    {
        $out = [];
        foreach (Router::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1')) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $out[] = ["{$method} {$route->uri()}", $route];
            }
        }

        return $out;
    }

    private static function needsAuth(Route $route): bool
    {
        return collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'auth:'));
    }

    private static function hasPermission(Route $route): bool
    {
        return collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'permission:'));
    }

    public function test_so_as_rotas_publicas_conhecidas_funcionam_sem_login(): void
    {
        $open = collect($this->apiRoutes())->reject(fn ($r) => self::needsAuth($r[1]))->map(fn ($r) => $r[0])->sort()->values()->all();
        $this->assertEqualsCanonicalizing(self::PUBLIC, $open, 'Rota pública nova? Revise a segurança e inclua aqui de propósito.');

        // E de fato respondem 401 sem login (parâmetros preenchidos com um id qualquer).
        foreach ($this->apiRoutes() as [$name, $route]) {
            if (! self::needsAuth($route)) {
                continue;
            }
            // Valor que respeita a restrição do parâmetro (uuid, número ou texto), para a rota casar.
            $uri = '/'.preg_replace_callback('/\{([^}?]+)\??\}/', function ($m) use ($route) {
                $pattern = $route->wheres[$m[1]] ?? null;
                if ($pattern !== null && preg_match('/^[\w-]+(\|[\w-]+)*$/', $pattern)) {
                    return explode('|', $pattern)[0]; // whereIn: lista de palavras
                }
                foreach ([(string) Str::uuid(), '1', 'abcdefgh', 'mercadopago', str_repeat('a', 32)] as $candidate) {
                    if ($pattern === null || preg_match('#^(?:'.$pattern.')$#', $candidate)) {
                        return $candidate;
                    }
                }

                return (string) Str::uuid();
            }, $route->uri());
            $method = explode(' ', $name)[0];
            $status = $this->json($method, $uri)->status();
            $this->assertSame(401, $status, "{$name} respondeu {$status} sem login.");
        }
    }

    public function test_toda_rota_com_login_exige_permissao_salvo_a_propria_conta(): void
    {
        $unguarded = collect($this->apiRoutes())->filter(fn ($r) => self::needsAuth($r[1]) && ! self::hasPermission($r[1]))->map(fn ($r) => $r[0])->values()->all();
        $this->assertEqualsCanonicalizing(self::OWN_ACCOUNT, $unguarded, 'Rota autenticada sem permission:… — proteja-a ou justifique aqui.');
    }

    public function test_uma_empresa_nao_le_registros_de_outra_pelo_id(): void
    {
        $modules = array_keys(config('erp.modules'));
        $mine = Tenant::factory()->create(['modules' => $modules]);
        $other = Tenant::factory()->create(['modules' => $modules]);
        $user = $this->tenantUser($mine, Permission::query()->pluck('code')->all());
        $ids = $this->recordsOf($other);

        foreach ($ids as $path => $id) {
            $status = $this->actingAs($user, 'sanctum')->getJson("/api/v1/{$path}/{$id}")->status();
            $this->assertContains($status, [403, 404], "GET {$path}/{id} de outra empresa respondeu {$status}.");
        }
        // Escrita também não alcança: editar a pessoa e o produto da outra empresa.
        $this->assertContains($this->putJson("/api/v1/people/{$ids['people']}", ['kind' => 'individual', 'name' => 'Invadido', 'roles' => ['customer']])->status(), [403, 404]);
        $this->assertContains($this->deleteJson("/api/v1/products/{$ids['products']}")->status(), [403, 404]);
        $this->assertNotNull(Product::withoutGlobalScopes()->find($ids['products']));
        $this->assertSame('Alvo', Person::withoutGlobalScopes()->find($ids['people'])->name);
    }

    /** Um registro de cada recurso na outra empresa. @return array<string, string> */
    private function recordsOf(Tenant $t): array
    {
        $branch = Branch::factory()->for($t)->create();
        $person = Person::factory()->create(['tenant_id' => $t->id, 'name' => 'Alvo', 'kind' => 'individual']);
        $product = Product::factory()->create(['tenant_id' => $t->id]);
        $foreignUser = User::factory()->forTenant($t)->create();
        $now = ['created_at' => now(), 'updated_at' => now()];
        $base = ['tenant_id' => $t->id] + $now;
        $id = fn () => (string) Str::uuid();
        $r = ['people' => $person->id, 'products' => $product->id, 'branches' => $branch->id, 'users' => $foreignUser->id, 'tenants' => $t->id];

        DB::table('sales_orders')->insert($base + ['id' => $r['sales-orders'] = $id(), 'branch_id' => $branch->id, 'type' => 'order', 'number' => 1, 'customer_id' => $person->id, 'issue_date' => now()->toDateString()]);
        DB::table('purchase_orders')->insert($base + ['id' => $r['purchase-orders'] = $id(), 'branch_id' => $branch->id, 'number' => 1, 'supplier_id' => $person->id, 'issue_date' => now()->toDateString()]);
        DB::table('titles')->insert($base + ['id' => $r['finance/titles'] = $id(), 'kind' => 'receivable', 'number' => 1, 'description' => 'x', 'issue_date' => now()->toDateString(), 'due_date' => now()->toDateString(), 'amount_cents' => 100]);
        $account = DB::table('financial_accounts')->where('tenant_id', $t->id)->value('id');
        if ($account === null) {
            DB::table('financial_accounts')->insert($base + ['id' => $account = $id(), 'name' => 'Caixa', 'type' => 'cash', 'opening_date' => now()->toDateString()]);
        }
        DB::table('cash_sessions')->insert($base + ['id' => $r['finance/cash-sessions'] = $id(), 'account_id' => $account, 'opening_balance_cents' => 0, 'opened_at' => now()]);
        DB::table('fiscal_documents')->insert($base + ['id' => $r['fiscal/documents'] = $id(), 'branch_id' => $branch->id, 'model' => 65, 'series' => 1, 'number' => 1, 'access_key' => str_repeat('1', 44),
            'environment' => 2, 'status' => 'authorized', 'total_cents' => 100, 'issued_at' => now(), 'xml' => '<x/>']);
        DB::table('food_tabs')->insert($base + ['id' => $r['food/tabs'] = $id(), 'branch_id' => $branch->id, 'number' => 1, 'opened_at' => now()]);
        DB::table('pets')->insert($base + ['id' => $r['pet/pets'] = $id(), 'tutor_id' => $person->id, 'name' => 'Rex', 'species' => 'dog']);
        DB::table('clinic_patients')->insert($base + ['id' => $r['clinic/patients'] = $id(), 'person_id' => $person->id]);
        $farm = $id();
        DB::table('agro_farms')->insert($base + ['id' => $farm, 'branch_id' => $branch->id, 'name' => 'f']);
        DB::table('agro_seasons')->insert($base + ['id' => $r['agro/seasons'] = $id(), 'farm_id' => $farm, 'product_id' => $product->id, 'name' => 's', 'crop' => 'soja', 'starts_on' => now()->toDateString()]);
        $insurer = $id();
        DB::table('clinic_insurers')->insert($base + ['id' => $insurer, 'person_id' => $person->id, 'name' => 'o']);
        DB::table('clinic_claim_batches')->insert($base + ['id' => $r['clinic/batches'] = $id(), 'insurer_id' => $insurer, 'number' => 1, 'total_cents' => 1, 'sent_at' => now()]);

        return $r;
    }
}
