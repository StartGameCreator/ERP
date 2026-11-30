<?php

namespace Tests\Feature\Billing;

use App\Models\User;
use App\Modules\Billing\Enums\BillingCycle;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\Plan;
use App\Modules\Billing\Services\BillingService;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\TenancyHelpers;
use Tests\TestCase;

class BillingApiTest extends TestCase
{
    use RefreshDatabase, TenancyHelpers;

    private Reseller $reseller;

    private Tenant $tenant;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reseller = Reseller::factory()->create(['modules' => ['estoque', 'food']]);
        $this->tenant = Tenant::factory()->for($this->reseller)->create();
        $this->seller = $this->resellerUser($this->reseller, ['billing.manage']);
    }

    /** @return array<string,mixed> */
    private function planPayload(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Essencial', 'trial_days' => 7, 'prices' => ['monthly' => 9900, 'yearly' => 99000],
            'limits' => ['max_users' => 5, 'max_branches' => 1], 'modules' => ['estoque'],
        ];
    }

    private function tenantPlan(): Plan
    {
        return Plan::factory()->monthly(9900)->create(['reseller_id' => $this->reseller->id]);
    }

    public function test_revendedor_cria_plano_com_precos_por_ciclo(): void
    {
        $this->actingAs($this->seller, 'sanctum')->postJson('/api/v1/billing/plans', $this->planPayload())
            ->assertCreated()
            ->assertJsonPath('data.audience', 'tenant')
            ->assertJsonPath('data.prices.monthly', 9900)
            ->assertJsonPath('data.prices.yearly', 99000)
            ->assertJsonPath('data.modules', ['estoque']);
    }

    public function test_revendedor_so_inclui_modulos_que_o_proprio_plano_libera(): void
    {
        $this->actingAs($this->seller, 'sanctum')->postJson('/api/v1/billing/plans', $this->planPayload(['modules' => ['fiscal']]))
            ->assertStatus(422)->assertJsonValidationErrors(['modules.0'], 'error.details');

        $this->getJson('/api/v1/billing/modules')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_plano_de_empresa_nao_aceita_limite_de_revendedor(): void
    {
        $this->actingAs($this->seller, 'sanctum')->postJson('/api/v1/billing/plans', $this->planPayload(['limits' => ['max_tenants' => 999]]))
            ->assertStatus(422)->assertJsonValidationErrors(['limits'], 'error.details');
    }

    public function test_plano_precisa_de_pelo_menos_um_preco(): void
    {
        $this->actingAs($this->seller, 'sanctum')->postJson('/api/v1/billing/plans', $this->planPayload(['prices' => ['monthly' => null]]))
            ->assertStatus(422)->assertJsonValidationErrors(['prices' => 'Informe o preço de pelo menos um ciclo.'], 'error.details');
    }

    public function test_revendedor_assina_plano_para_a_sua_empresa(): void
    {
        $plan = $this->tenantPlan();

        $this->actingAs($this->seller, 'sanctum')
            ->postJson('/api/v1/billing/subscriptions', ['customer_id' => $this->tenant->id, 'plan_id' => $plan->id, 'cycle' => 'monthly'])
            ->assertCreated()
            ->assertJsonPath('data.customer.name', $this->tenant->trade_name)
            ->assertJsonPath('data.status', 'active');

        $this->getJson('/api/v1/billing/invoices')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.amount_cents', 9900);
    }

    public function test_ciclo_nao_oferecido_pelo_plano_e_recusado(): void
    {
        $this->actingAs($this->seller, 'sanctum')
            ->postJson('/api/v1/billing/subscriptions', ['customer_id' => $this->tenant->id, 'plan_id' => $this->tenantPlan()->id, 'cycle' => 'yearly'])
            ->assertStatus(422)->assertJsonValidationErrors(['cycle' => 'O plano não é oferecido no ciclo Anual.'], 'error.details');
    }

    public function test_revendedor_nao_assina_empresa_de_outro_nem_usa_plano_da_plataforma(): void
    {
        $foreign = Tenant::factory()->create();
        $platformPlan = Plan::factory()->monthly()->create(['reseller_id' => null]);
        $this->actingAs($this->seller, 'sanctum');

        $this->postJson('/api/v1/billing/subscriptions', ['customer_id' => $foreign->id, 'plan_id' => $this->tenantPlan()->id, 'cycle' => 'monthly'])
            ->assertStatus(422)->assertJsonValidationErrors(['customer_id'], 'error.details');
        $this->postJson('/api/v1/billing/subscriptions', ['customer_id' => $this->tenant->id, 'plan_id' => $platformPlan->id, 'cycle' => 'monthly'])
            ->assertStatus(422)->assertJsonValidationErrors(['plan_id'], 'error.details');
    }

    public function test_revendedor_da_baixa_na_fatura_da_sua_empresa(): void
    {
        app(BillingService::class)->subscribe($this->tenantPlan(), BillingCycle::Monthly, $this->tenant);
        $invoice = Invoice::sole();

        $this->actingAs($this->seller, 'sanctum')->postJson("/api/v1/billing/invoices/{$invoice->id}/pay", ['method' => 'pix'])
            ->assertOk()->assertJsonPath('data.status', 'paid')->assertJsonPath('data.payment_method', 'pix');
    }

    public function test_revendedor_nao_da_baixa_na_propria_fatura_com_a_plataforma(): void
    {
        $platformPlan = Plan::factory()->monthly()->create(['reseller_id' => null]);
        app(BillingService::class)->subscribe($platformPlan, BillingCycle::Monthly, $this->reseller);
        $own = Invoice::sole();

        $this->actingAs($this->seller, 'sanctum')->postJson("/api/v1/billing/invoices/{$own->id}/pay", ['method' => 'pix'])->assertStatus(404);
        $this->assertSame('open', $own->fresh()->status);
    }

    public function test_plataforma_assina_revendedor_e_aplica_limite_e_modulos(): void
    {
        $plan = Plan::factory()->monthly(50000)->create(['reseller_id' => null, 'limits' => ['max_tenants' => 30], 'modules' => ['estoque', 'fiscal']]);

        $this->actingAs($this->platformAdmin(), 'sanctum')
            ->postJson('/api/v1/billing/subscriptions', ['customer_id' => $this->reseller->id, 'plan_id' => $plan->id, 'cycle' => 'monthly'])
            ->assertCreated()->assertJsonPath('data.customer.type', 'reseller');

        $this->assertSame([30, ['estoque', 'fiscal']], [$this->reseller->fresh()->max_tenants, $this->reseller->fresh()->modules]);
    }

    public function test_empresa_ve_a_propria_assinatura_e_faturas_mas_nao_vende(): void
    {
        app(BillingService::class)->subscribe($this->tenantPlan(), BillingCycle::Monthly, $this->tenant);
        $user = $this->tenantUser($this->tenant, ['billing.view', 'billing.manage']);
        $this->actingAs($user, 'sanctum');

        $this->getJson('/api/v1/billing/my')->assertOk()
            ->assertJsonPath('data.subscription.status', 'active')
            ->assertJsonCount(1, 'data.invoices');
        $this->getJson('/api/v1/billing/plans')->assertStatus(403);
    }

    public function test_me_traz_os_modulos_liberados(): void
    {
        $this->tenant->forceFill(['modules' => ['estoque']])->save();

        $this->actingAs($this->tenantUser($this->tenant), 'sanctum')->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.user.modules', ['estoque']);
    }

    public function test_rota_de_modulo_nao_contratado_responde_403(): void
    {
        Route::middleware(['api', 'auth:sanctum', 'module:food'])->get('/api/v1/_teste-modulo', fn () => response()->json(['ok' => true]));
        $user = $this->tenantUser($this->tenant);

        $this->actingAs($user, 'sanctum')->getJson('/api/v1/_teste-modulo')->assertStatus(403);

        $this->tenant->forceFill(['modules' => ['food']])->save();
        $this->actingAs($user, 'sanctum')->getJson('/api/v1/_teste-modulo')->assertOk();
    }
}
