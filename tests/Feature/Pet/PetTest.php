<?php

namespace Tests\Feature\Pet;

use App\Modules\Agenda\Models\Appointment;
use App\Modules\Agenda\Notifications\AppointmentNotice;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\MasterData\Models\PaymentMethod;
use App\Modules\MasterData\Models\Product;
use App\Modules\Pet\Models\Pet;
use App\Modules\Pet\Notifications\VaccineReminder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\TradeScenario;
use Tests\TestCase;

/** Pet (14): pets e tutores, prontuário veterinário, vacinas a vencer com lembrete e o pet no agendamento (pronto para buscar). */
class PetTest extends TestCase
{
    use RefreshDatabase, TradeScenario;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-07 08:00', 'America/Sao_Paulo')->utc());
        Notification::fake();
        $this->setUpTrade(['pet.manage', 'pet.records', 'agenda.book', 'agenda.manage', 'cash.operate', 'finance.view']);
        $this->tenant->forceFill(['modules' => ['agenda', 'pet', 'financeiro'], 'timezone' => 'America/Sao_Paulo', 'trade_name' => 'Pet Feliz'])->save();
        $this->actingAs($this->user, 'sanctum');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function rex(): array
    {
        return $this->postJson('/api/v1/pet/pets', ['name' => 'Rex', 'species' => 'dog', 'breed' => 'SRD', 'sex' => 'male', 'size' => 'medium',
            'tutor' => ['name' => 'Carla Dias', 'phone' => '11944443333', 'email' => 'carla@example.com']])->assertCreated()->json('data');
    }

    public function test_pet_com_tutor_prontuario_e_equipe_sem_registro_clinico(): void
    {
        $rex = $this->rex();
        $this->assertSame(['Rex', 'Carla Dias'], [$rex['name'], $rex['tutor']['name']]);
        $this->assertSame(['Rex'], array_column($this->getJson('/api/v1/pet/pets?q=4444')->assertOk()->json('data'), 'name'));
        $this->assertSame(['Rex'], array_column($this->getJson("/api/v1/pet/pets?tutor_id={$rex['tutor_id']}")->json('data'), 'name'));
        $this->putJson("/api/v1/pet/pets/{$rex['id']}", ['microchip' => 'abc'])->assertStatus(422)->assertJsonValidationErrors(['microchip'], 'error.details');

        $this->postJson("/api/v1/pet/pets/{$rex['id']}/records", ['kind' => 'consultation', 'body' => ['text' => 'Otite leve.', 'weight_kg' => 18.4]])->assertCreated();
        $this->postJson("/api/v1/pet/pets/{$rex['id']}/records", ['kind' => 'vaccine', 'body' => ['text' => '']])->assertStatus(422)->assertJsonValidationErrors(['body'], 'error.details');
        $this->postJson("/api/v1/pet/pets/{$rex['id']}/records", ['kind' => 'vaccine', 'body' => ['product' => 'V10', 'batch' => 'L123'], 'next_due_on' => '2027-12-07'])
            ->assertCreated()->assertJsonPath('data.next_due_on', '2027-12-07')->assertJsonPath('data.body.batch', 'L123');
        $this->assertSame('18.40', $this->getJson("/api/v1/pet/pets/{$rex['id']}")->json('data.weight_kg'));

        // Equipe do banho e tosa: registra banho, não registra consulta e não vê o prontuário clínico.
        $groomer = $this->tenantUser($this->tenant, ['pet.manage']);
        $this->actingAs($groomer, 'sanctum')->postJson("/api/v1/pet/pets/{$rex['id']}/records", ['kind' => 'consultation', 'body' => ['text' => 'x']])->assertStatus(422);
        $this->postJson("/api/v1/pet/pets/{$rex['id']}/records", ['kind' => 'grooming', 'body' => ['text' => 'Banho e tosa higiênica; nós no pelo.']])->assertCreated();
        $this->assertEqualsCanonicalizing(['vaccine', 'grooming'], array_column($this->getJson("/api/v1/pet/pets/{$rex['id']}")->json('data.records'), 'kind'));
    }

    public function test_banho_agendado_para_o_pet_fica_pronto_avisa_o_tutor_e_fecha_no_caixa(): void
    {
        $rex = $this->rex();
        $bath = Product::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'service', 'name' => 'Banho', 'unit_id' => $this->bolo->unit_id, 'price_cents' => 60_00, 'duration_minutes' => 60]);
        $pro = $this->postJson('/api/v1/agenda/professionals', ['branch_id' => $this->branch->id, 'name' => 'Júlia'])->json('data.id');
        $this->putJson("/api/v1/agenda/professionals/{$pro}/services", ['services' => [['product_id' => $bath->id]]])->assertOk();
        $at = Carbon::parse('2026-12-07 10:00', 'America/Sao_Paulo')->toIso8601String();
        $this->postJson('/api/v1/agenda/appointments', ['professional_id' => $pro, 'product_id' => $bath->id, 'starts_at' => $at, 'pet_id' => $rex['id'], 'customer_id' => $this->customer->id])
            ->assertStatus(422)->assertJsonValidationErrors(['pet_id'], 'error.details');
        $a = $this->postJson('/api/v1/agenda/appointments', ['professional_id' => $pro, 'product_id' => $bath->id, 'starts_at' => $at, 'pet_id' => $rex['id']])->assertCreated()->json('data');
        $this->assertSame(['Rex', 'Carla Dias', $rex['tutor_id'], 'carla@example.com'], [$a['pet'], $a['customer_name'], $a['customer_id'], $a['customer_email']]);

        foreach (['arrived', 'in_service', 'ready'] as $status) {
            $this->postJson("/api/v1/agenda/appointments/{$a['id']}/status", ['status' => $status])->assertOk()->assertJsonPath('data.status', $status);
        }
        $this->assertNotNull(Appointment::withoutGlobalScopes()->find($a['id'])->ready_at);
        Notification::assertSentOnDemand(AppointmentNotice::class, fn ($n, $c, AnonymousNotifiable $to) => $n->kind === 'ready' && $to->routes['mail'] === 'carla@example.com');
        $mail = (new AppointmentNotice($a['id'], 'ready'))->toMail(new AnonymousNotifiable);
        $this->assertSame('Rex está pronto para buscar — Pet Feliz', $mail->subject);

        $cash = FinancialAccount::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('type', 'cash')->sole();
        $session = $this->postJson('/api/v1/finance/cash-sessions', ['account_id' => $cash->id])->assertCreated()->json('data.id');
        $money = PaymentMethod::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('type', 'cash')->sole();
        $this->postJson('/api/v1/agenda/checkout', ['appointment_ids' => [$a['id']], 'cash_session_id' => $session, 'payments' => [['payment_method_id' => $money->id, 'amount_cents' => 60_00]]])->assertCreated();
        $this->assertSame(['Banho'], array_column($this->getJson("/api/v1/pet/pets/{$rex['id']}")->json('data.appointments'), 'service'));
    }

    public function test_vacinas_a_vencer_e_lembrete_uma_vez_sem_contar_dose_ja_renovada(): void
    {
        $rex = $this->rex();
        $mia = $this->postJson('/api/v1/pet/pets', ['name' => 'Mia', 'species' => 'cat', 'tutor_id' => $rex['tutor_id']])->assertCreated()->json('data');
        $record = fn (array $pet, string $product, string $on, string $next) => $this->postJson("/api/v1/pet/pets/{$pet['id']}/records",
            ['kind' => 'vaccine', 'performed_on' => $on, 'next_due_on' => $next, 'body' => ['product' => $product]])->assertCreated();
        $record($rex, 'Antirrábica', '2025-12-10', '2026-12-10');   // vence em 3 dias
        $record($mia, 'V4', '2025-11-30', '2026-11-30');            // atrasada
        $record($mia, 'Antirrábica', '2025-12-01', '2026-12-30');   // vence em 23 dias
        $record($rex, 'V10', '2025-12-01', '2026-12-08');           // venceria amanhã...
        $record($rex, 'V10', '2026-12-05', '2027-12-05');           // ...mas já foi renovada

        $due = $this->getJson('/api/v1/pet/vaccines/due?days=15')->assertOk()->json('data');
        $this->assertSame([['Mia', 'V4', true], ['Rex', 'Antirrábica', false]], array_map(fn ($d) => [$d['pet']['name'], $d['product'], $d['overdue']], $due));

        $this->artisan('erp:pet:vaccine-remind')->expectsOutput('Lembretes enviados: 1.')->assertSuccessful();
        $this->artisan('erp:pet:vaccine-remind')->expectsOutput('Lembretes enviados: 0.')->assertSuccessful();
        Notification::assertSentOnDemandTimes(VaccineReminder::class, 1);
    }

    public function test_sem_modulo_pet_nao_acessa(): void
    {
        $this->tenant->forceFill(['modules' => ['agenda']])->save();
        $this->getJson('/api/v1/pet/pets')->assertForbidden();
        $this->assertSame(0, Pet::withoutGlobalScopes()->count());
    }
}
