<?php

namespace Tests\Feature\Clinic;

use App\Modules\Agenda\Models\Appointment;
use App\Modules\Clinic\Models\Claim;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\Title;
use App\Modules\MasterData\Models\PaymentMethod;
use App\Modules\MasterData\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\TradeScenario;
use Tests\TestCase;

/**
 * Convênios (13B): operadora "Saúde Total" (ANS 123456, paga em 30 dias), plano Ouro; consulta R$ 200 particular,
 * R$ 120 pelo convênio (TUSS 10101012), sem coparticipação; retorno R$ 80 pelo convênio com R$ 20 de coparticipação.
 */
class InsuranceTest extends TestCase
{
    use RefreshDatabase, TradeScenario;

    private Product $visit;

    private Product $followUp;

    private string $pro;

    private array $insurer;

    private array $patient;

    private string $card;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-07 08:00', 'America/Sao_Paulo')->utc());
        $this->setUpTrade(['clinic.patients', 'clinic.billing', 'agenda.book', 'agenda.manage', 'cash.operate', 'finance.view']);
        $this->tenant->forceFill(['modules' => ['agenda', 'clinicas', 'financeiro'], 'timezone' => 'America/Sao_Paulo'])->save();
        $this->actingAs($this->user, 'sanctum');
        $un = $this->bolo->unit_id;
        $this->visit = Product::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'service', 'name' => 'Consulta', 'unit_id' => $un, 'price_cents' => 200_00, 'duration_minutes' => 30]);
        $this->followUp = Product::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'service', 'name' => 'Retorno', 'unit_id' => $un, 'price_cents' => 100_00, 'duration_minutes' => 30]);
        $this->pro = $this->postJson('/api/v1/agenda/professionals', ['branch_id' => $this->branch->id, 'name' => 'Dra. Ana'])->json('data.id');
        $this->putJson("/api/v1/agenda/professionals/{$this->pro}/services", ['services' => [['product_id' => $this->visit->id], ['product_id' => $this->followUp->id]]])->assertOk();

        $this->insurer = $this->postJson('/api/v1/clinic/insurers', ['name' => 'Saúde Total', 'ans_code' => '123456', 'payment_days' => 30])->assertCreated()->json('data');
        $this->insurer = $this->postJson("/api/v1/clinic/insurers/{$this->insurer['id']}/plans", ['name' => 'Ouro'])->assertCreated()->json('data');
        $this->putJson("/api/v1/clinic/insurers/{$this->insurer['id']}/prices", ['prices' => [
            ['product_id' => $this->visit->id, 'price_cents' => 120_00, 'tuss_code' => '10101012'],
            ['product_id' => $this->followUp->id, 'price_cents' => 80_00, 'copay_cents' => 20_00],
        ]])->assertOk()->assertJsonCount(2, 'data.prices');
        $this->patient = $this->postJson('/api/v1/clinic/patients', ['name' => 'Maria Silva'])->assertCreated()->json('data');
        $this->card = $this->postJson("/api/v1/clinic/patients/{$this->patient['id']}/cards", ['plan_id' => $this->insurer['plans'][0]['id'], 'number' => '0001234500',
            'valid_until' => '2027-12-31'])->assertCreated()->json('data.id');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function book(string $time, Product $service, array $extra = []): TestResponse
    {
        return $this->postJson('/api/v1/agenda/appointments', $extra + ['professional_id' => $this->pro, 'product_id' => $service->id, 'customer_id' => $this->patient['person_id'],
            'card_id' => $this->card, 'authorization' => 'A-77', 'starts_at' => Carbon::parse("2026-12-07 {$time}", 'America/Sao_Paulo')->toIso8601String()]);
    }

    public function test_convenio_gera_guias_lote_titulo_e_retorno_com_glosa(): void
    {
        // Consulta só de convênio: nada a cobrar do paciente; conclui e gera a guia de R$ 120.
        $visit = $this->book('09:00', $this->visit)->assertCreated()->json('data');
        $this->assertSame([0, 120_00, 'A-77'], [$visit['price_cents'], $visit['insurer_price_cents'], $visit['authorization']]);
        $this->postJson("/api/v1/clinic/appointments/{$visit['id']}/conclude")->assertCreated()->assertJsonPath('data.amount_cents', 120_00)->assertJsonPath('data.tuss_code', '10101012');
        $this->postJson("/api/v1/clinic/appointments/{$visit['id']}/conclude")->assertStatus(422);

        // Retorno com coparticipação: R$ 20 no caixa e guia de R$ 80 para a operadora.
        $follow = $this->book('10:00', $this->followUp)->assertCreated()->json('data');
        $this->assertSame(20_00, $follow['price_cents']);
        $this->postJson("/api/v1/clinic/appointments/{$follow['id']}/conclude")->assertStatus(422);
        $cash = FinancialAccount::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('type', 'cash')->sole();
        $session = $this->postJson('/api/v1/finance/cash-sessions', ['account_id' => $cash->id])->assertCreated()->json('data.id');
        $money = PaymentMethod::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('type', 'cash')->sole();
        $this->postJson('/api/v1/agenda/checkout', ['appointment_ids' => [$follow['id']], 'cash_session_id' => $session,
            'payments' => [['payment_method_id' => $money->id, 'amount_cents' => 20_00]]])->assertCreated();
        $this->assertSame(['pending', 80_00], [Claim::withoutGlobalScopes()->where('appointment_id', $follow['id'])->value('status'), (int) Claim::withoutGlobalScopes()->where('appointment_id', $follow['id'])->value('amount_cents')]);

        // Lote: as duas guias, título a receber da operadora para 30 dias.
        $batch = $this->postJson('/api/v1/clinic/batches', ['insurer_id' => $this->insurer['id']])->assertCreated()->json('data');
        $this->assertSame([1, 200_00, 2], [$batch['number'], $batch['total_cents'], count($batch['claims'])]);
        $title = Title::withoutGlobalScopes()->findOrFail($batch['title_id']);
        $this->assertSame([200_00, 'receivable', $this->insurer['person_id'], '2027-01-06'], [$title->amount_cents, $title->kind, $title->person_id, $title->due_date->toDateString()]);
        $this->postJson('/api/v1/clinic/batches', ['insurer_id' => $this->insurer['id']])->assertStatus(422);

        $csv = $this->get("/api/v1/clinic/batches/{$batch['id']}/export")->assertOk()->streamedContent();
        $this->assertStringContainsString('07/12/2026;"Maria Silva";0001234500;A-77;10101012;Consulta;120,00', $csv);

        // Retorno: retorno glosado em R$ 30 (sem motivo é recusado); consulta paga inteira.
        $followClaim = collect($batch['claims'])->firstWhere('procedure', 'Retorno');
        $this->postJson("/api/v1/clinic/batches/{$batch['id']}/settle", ['claims' => [['id' => $followClaim['id'], 'paid_cents' => 50_00]]])->assertStatus(422);
        $settled = $this->postJson("/api/v1/clinic/batches/{$batch['id']}/settle", ['claims' => [['id' => $followClaim['id'], 'paid_cents' => 50_00, 'denial_reason' => 'Retorno em menos de 30 dias']]])
            ->assertOk()->json('data');
        $this->assertSame(['settled', 170_00, 30_00], [$settled['status'], $settled['paid_cents'], $settled['denied_cents']]);
        $this->assertEqualsCanonicalizing(['paid', 'partial'], array_column($settled['claims'], 'status'));
        $this->assertSame(170_00, Title::withoutGlobalScopes()->findOrFail($batch['title_id'])->amount_cents);
        $this->postJson("/api/v1/clinic/batches/{$batch['id']}/settle", ['claims' => []])->assertStatus(422);
    }

    public function test_carteirinha_precisa_ser_do_paciente_valida_e_com_preco(): void
    {
        $other = $this->postJson('/api/v1/clinic/patients', ['name' => 'Outro Paciente'])->json('data');
        $this->book('09:00', $this->visit, ['customer_id' => $other['person_id']])->assertStatus(422)->assertJsonValidationErrors(['card_id' => 'A carteirinha não é do cliente deste agendamento.'], 'error.details');

        $this->patchJson("/api/v1/clinic/cards/{$this->card}", ['valid_until' => '2026-12-01'])->assertOk();
        $this->book('09:00', $this->visit)->assertStatus(422)->assertJsonValidationErrors(['card_id' => 'Carteirinha vencida em 01/12/2026.'], 'error.details');
        $this->patchJson("/api/v1/clinic/cards/{$this->card}", ['valid_until' => null])->assertOk();

        $exam = Product::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'service', 'name' => 'Eletro', 'unit_id' => $this->bolo->unit_id]);
        $this->putJson("/api/v1/agenda/professionals/{$this->pro}/services", ['services' => [['product_id' => $this->visit->id], ['product_id' => $exam->id]]])->assertOk();
        $this->book('09:00', $exam)->assertStatus(422)->assertJsonValidationErrors(['card_id'], 'error.details');

        // Particular continua igual: preço da tabela, sem guia.
        $private = $this->book('11:00', $this->visit, ['card_id' => null])->assertCreated()->json('data');
        $this->assertSame([200_00, null], [$private['price_cents'], $private['insurer_price_cents']]);
        $this->postJson("/api/v1/clinic/appointments/{$private['id']}/conclude")->assertStatus(422);
        $this->assertSame(0, Claim::withoutGlobalScopes()->count());
        $this->assertNull(Appointment::withoutGlobalScopes()->find($private['id'])->card_id);
    }

    public function test_recepcao_nao_configura_convenio_nem_faturamento(): void
    {
        $reception = $this->tenantUser($this->tenant, ['clinic.patients', 'agenda.book']);
        $this->actingAs($reception, 'sanctum')->getJson('/api/v1/clinic/insurers')->assertOk()->assertJsonPath('data.0.name', 'Saúde Total');
        $this->postJson('/api/v1/clinic/insurers', ['name' => 'X'])->assertForbidden();
        $this->getJson('/api/v1/clinic/batches')->assertForbidden();
    }
}
