<?php

namespace Tests\Feature\Billing;

use App\Models\User;
use App\Modules\Billing\Enums\BillingCycle;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\Plan;
use App\Modules\Billing\Models\Subscription;
use App\Modules\Billing\Notifications\BillingNotice;
use App\Modules\Billing\Services\BillingService;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\TenancyHelpers;
use Tests\TestCase;

/** Ciclo da cobrança: teste grátis → ativa → em atraso → suspensa → reativada ao pagar. */
class BillingLifecycleTest extends TestCase
{
    use RefreshDatabase, TenancyHelpers;

    private BillingService $billing;

    private Reseller $reseller;

    private Tenant $tenant;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Notification::fake();
        $this->travelTo(now()->setDate(2026, 1, 10)->setTime(9, 0));
        $this->billing = app(BillingService::class);
        $this->reseller = Reseller::factory()->create();
        $this->tenant = Tenant::factory()->for($this->reseller)->create();
        $this->plan = Plan::factory()->monthly(9900)->create([
            'reseller_id' => $this->reseller->id, 'limits' => ['max_users' => 5, 'max_branches' => 2], 'modules' => ['estoque'],
        ]);
    }

    private function subscribe(?Plan $plan = null): Subscription
    {
        return $this->billing->subscribe($plan ?? $this->plan, BillingCycle::Monthly, $this->tenant);
    }

    public function test_assinatura_sem_teste_gratis_emite_a_primeira_fatura_e_aplica_o_plano(): void
    {
        $subscription = $this->subscribe();

        $this->assertSame('active', $subscription->status);
        $invoice = Invoice::where('subscription_id', $subscription->id)->sole();
        $this->assertSame(9900, $invoice->amount_cents);
        $this->assertSame('2026-01-15', $invoice->due_at->toDateString()); // início + 5 dias
        $this->tenant->refresh();
        $this->assertSame([5, 2, ['estoque']], [$this->tenant->max_users, $this->tenant->max_branches, $this->tenant->modules]);
    }

    public function test_teste_gratis_adia_a_cobranca_ate_o_fim_do_periodo(): void
    {
        $trial = Plan::factory()->monthly()->create(['reseller_id' => $this->reseller->id, 'trial_days' => 14]);
        $subscription = $this->subscribe($trial);
        $this->assertSame('trialing', $subscription->status);
        $this->assertSame(0, Invoice::count());

        $this->travel(15)->days();
        $this->billing->run();

        $this->assertSame('active', $subscription->fresh()->status);
        $this->assertSame('2026-01-24', Invoice::sole()->period_start->toDateString());
    }

    public function test_teste_gratis_vale_so_na_primeira_assinatura(): void
    {
        $trial = Plan::factory()->monthly()->create(['reseller_id' => $this->reseller->id, 'trial_days' => 14]);
        $this->billing->cancel($this->subscribe($trial));

        $this->assertSame('active', $this->subscribe($trial)->status);
    }

    public function test_novos_periodos_geram_faturas_sem_pular_nenhum(): void
    {
        $subscription = $this->subscribe();
        Invoice::query()->update(['status' => 'paid']);

        $this->travelTo(now()->addMonths(3)->addDay());
        $this->billing->run();

        $this->assertSame(4, Invoice::where('subscription_id', $subscription->id)->count());
        $this->assertSame('2026-05-10', $subscription->fresh()->current_period_end->toDateString());
    }

    public function test_fatura_vencida_deixa_em_atraso_e_avisa_o_cliente(): void
    {
        $admin = User::factory()->forTenant($this->tenant)->create();
        $this->grant($admin, ['billing.view']);
        $subscription = $this->subscribe();

        $this->travel(6)->days();
        $this->billing->run();

        $this->assertSame('past_due', $subscription->fresh()->status);
        $this->assertSame('active', $this->tenant->fresh()->status);
        Notification::assertSentTo($admin, BillingNotice::class, fn (BillingNotice $n) => $n->event === 'billing.past_due');
    }

    public function test_apos_a_carencia_a_empresa_e_suspensa_e_perde_o_acesso(): void
    {
        $user = User::factory()->forTenant($this->tenant)->create();
        $subscription = $this->subscribe();

        $this->travel(6)->days();
        $this->billing->run();
        $this->travel(8)->days();
        $this->billing->run();

        $this->assertSame('suspended', $subscription->fresh()->status);
        $this->assertSame(['suspended', 'billing'], [$this->tenant->fresh()->status, $this->tenant->fresh()->suspended_reason]);
        $this->actingAs($user, 'sanctum')->getJson('/api/v1/me')->assertStatus(403)->assertJsonPath('error.code', 'ACCOUNT_SUSPENDED');
    }

    public function test_pagamento_reativa_a_assinatura_e_o_acesso(): void
    {
        $subscription = $this->subscribe();
        $this->travel(20)->days();
        $this->billing->run();
        $this->billing->run();

        $this->billing->markPaid(Invoice::sole(), 'pix', null, null, $this->platformAdmin());

        $this->assertSame('active', $subscription->fresh()->status);
        $this->assertSame('active', $this->tenant->fresh()->status);
        $this->assertNull($this->tenant->fresh()->suspended_reason);
    }

    public function test_pagamento_nao_reativa_empresa_suspensa_manualmente(): void
    {
        $this->subscribe();
        $this->tenant->update(['status' => 'suspended']);

        $this->billing->markPaid(Invoice::sole(), 'pix', null, null, $this->platformAdmin());

        $this->assertSame(['suspended', 'manual'], [$this->tenant->fresh()->status, $this->tenant->fresh()->suspended_reason]);
    }

    public function test_cancelar_anula_faturas_abertas_e_devolve_o_acesso_suspenso_pela_cobranca(): void
    {
        $subscription = $this->subscribe();
        $this->travel(20)->days();
        $this->billing->run();
        $this->billing->run();

        $this->billing->cancel($subscription);

        $this->assertSame('void', Invoice::sole()->status);
        $this->assertSame('active', $this->tenant->fresh()->status);
    }

    public function test_nao_permite_duas_assinaturas_vigentes(): void
    {
        $this->subscribe();

        $this->expectException(ValidationException::class);
        $this->subscribe();
    }

    public function test_revendedor_suspenso_pela_plataforma_derruba_suas_empresas(): void
    {
        $platformPlan = Plan::factory()->monthly(50000)->create(['reseller_id' => null, 'limits' => ['max_tenants' => 20], 'modules' => ['estoque', 'fiscal']]);
        $user = User::factory()->forTenant($this->tenant)->create();
        $this->billing->subscribe($platformPlan, BillingCycle::Monthly, $this->reseller);
        $this->assertSame([20, ['estoque', 'fiscal']], [$this->reseller->fresh()->max_tenants, $this->reseller->fresh()->modules]);

        $this->travel(20)->days();
        $this->billing->run();
        $this->billing->run();

        $this->assertSame('suspended', $this->reseller->fresh()->status);
        $this->actingAs($user, 'sanctum')->getJson('/api/v1/me')->assertStatus(403);
    }
}
