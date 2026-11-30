<?php

namespace Tests\Feature\Agenda;

use App\Modules\Agenda\Models\Appointment;
use App\Modules\Agenda\Notifications\AppointmentNotice;
use App\Modules\MasterData\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\TradeScenario;
use Tests\TestCase;

/**
 * Agenda 12B: link público da filial, horários livres com antecedência mínima (60 min) e limite (30 dias), reserva sem
 * login, consulta/cancelamento pelo código e lembrete por e-mail. Agora: segunda 07/12/2026 08:00 (São Paulo).
 */
class OnlineBookingTest extends TestCase
{
    use RefreshDatabase, TradeScenario;

    private Product $cut;

    private string $pro;

    private const SLUG = 'barbearia-do-carlos';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-07 08:00', 'America/Sao_Paulo')->utc());
        Notification::fake();
        $this->setUpTrade(['agenda.book', 'agenda.manage']);
        $this->tenant->forceFill(['modules' => ['estoque', 'agenda'], 'timezone' => 'America/Sao_Paulo', 'trade_name' => 'Barbearia do Carlos'])->save();
        $this->actingAs($this->user, 'sanctum');
        $this->cut = Product::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'service', 'name' => 'Corte', 'unit_id' => $this->bolo->unit_id, 'price_cents' => 40_00, 'duration_minutes' => 30]);
        $this->pro = $this->addProfessional('Carlos');
        $this->putJson('/api/v1/agenda/online', ['branch_id' => $this->branch->id, 'enabled' => true, 'slug' => self::SLUG])->assertOk()
            ->assertJsonPath('data.enabled', true)->assertJsonPath('data.min_notice_minutes', 60)->assertJsonPath('data.reminder_hours', 24);
        $this->app['auth']->forgetGuards();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function addProfessional(string $name): string
    {
        $id = $this->postJson('/api/v1/agenda/professionals', ['branch_id' => $this->branch->id, 'name' => $name])->assertCreated()->json('data.id');
        $this->putJson("/api/v1/agenda/professionals/{$id}/services", ['services' => [['product_id' => $this->cut->id]]])->assertOk();

        return $id;
    }

    private function at(string $date, string $time): string
    {
        return Carbon::parse("{$date} {$time}", 'America/Sao_Paulo')->utc()->toIso8601String();
    }

    private function bookAt(string $date, string $time, array $extra = []): TestResponse
    {
        return $this->postJson('/api/v1/public/agenda/'.self::SLUG.'/appointments', $extra + ['product_id' => $this->cut->id, 'starts_at' => $this->at($date, $time),
            'name' => 'Marina', 'phone' => '(11) 98888-7777', 'email' => 'marina@example.com']);
    }

    public function test_cliente_agenda_sem_login_e_recebe_a_confirmacao(): void
    {
        $page = $this->getJson('/api/v1/public/agenda/'.self::SLUG)->assertOk()->json('data');
        $this->assertSame(['Barbearia do Carlos', ['Corte'], ['Carlos']], [$page['company'], array_column($page['services'], 'name'), array_column($page['professionals'], 'name')]);

        // Antecedência de 60 min: o primeiro horário de hoje é 09:00 (expediente padrão 9h–18h).
        $slots = $this->getJson('/api/v1/public/agenda/'.self::SLUG."/slots?product_id={$this->cut->id}&date=2026-12-07")->assertOk()->json('data');
        $this->assertSame([$this->at('2026-12-07', '09:00'), 'Carlos'], [$slots[0]['starts_at'], $slots[0]['professional']]);

        $booked = $this->bookAt('2026-12-07', '09:00')->assertCreated()->json('data');
        // Cancelamento pelo link só até 120 min antes: às 08:00, o das 09:00 já não pode.
        $this->assertSame(['booked', 'Corte', 'Carlos', false], [$booked['status'], $booked['service'], $booked['professional'], $booked['can_cancel']]);
        $appointment = Appointment::withoutGlobalScopes()->where('public_token', $booked['token'])->sole();
        $this->assertSame(['online', 'marina@example.com', 40_00], [$appointment->source, $appointment->customer_email, $appointment->price_cents]);
        Notification::assertSentOnDemand(AppointmentNotice::class, fn ($n, $channels, AnonymousNotifiable $to) => $n->kind === 'booked' && $to->routes['mail'] === 'marina@example.com');

        $mail = (new AppointmentNotice($appointment->id, 'booked'))->toMail(new AnonymousNotifiable);
        $this->assertSame('Agendamento confirmado — Barbearia do Carlos', $mail->subject);
        $this->assertStringEndsWith('/agendar/'.self::SLUG.'/reserva/'.$booked['token'], $mail->actionUrl);

        // Mesmo horário: Carlos está ocupado; com outra profissional, vai para ela.
        $this->bookAt('2026-12-07', '09:00')->assertStatus(422);
        $this->actingAs($this->user, 'sanctum');
        $this->addProfessional('Dani');
        $this->app['auth']->forgetGuards();
        $this->bookAt('2026-12-07', '09:00')->assertCreated()->assertJsonPath('data.professional', 'Dani');
    }

    public function test_antecedencia_limite_de_dias_e_cancelamento_pelo_codigo(): void
    {
        $this->bookAt('2026-12-07', '08:30')->assertStatus(422)->assertJsonValidationErrors(['starts_at'], 'error.details');
        $this->bookAt('2027-01-12', '10:00')->assertStatus(422); // além de 30 dias
        $this->bookAt('2026-12-07', '10:00', ['phone' => '123'])->assertStatus(422)->assertJsonValidationErrors(['phone' => 'Informe o telefone com DDD.'], 'error.details');

        $token = $this->bookAt('2026-12-07', '10:00')->assertCreated()->json('data.token');
        $this->getJson("/api/v1/public/agenda/bookings/{$token}")->assertOk()->assertJsonPath('data.can_cancel', true);
        $this->postJson("/api/v1/public/agenda/bookings/{$token}/cancel")->assertOk()->assertJsonPath('data.status', 'canceled');
        $this->postJson("/api/v1/public/agenda/bookings/{$token}/cancel")->assertStatus(422);
        Notification::assertSentOnDemand(AppointmentNotice::class, fn ($n) => $n->kind === 'canceled');

        // Perto do horário, só falando com o estabelecimento (limite de 120 min).
        $late = $this->bookAt('2026-12-07', '09:30')->assertCreated()->json('data');
        $this->assertFalse($late['can_cancel']);
        $this->postJson("/api/v1/public/agenda/bookings/{$late['token']}/cancel")->assertStatus(422);
        $this->getJson('/api/v1/public/agenda/bookings/'.str_repeat('x', 32))->assertNotFound();
    }

    public function test_link_desligado_ou_sem_modulo_nao_abre(): void
    {
        $this->getJson('/api/v1/public/agenda/nao-existe')->assertNotFound();
        $this->tenant->forceFill(['modules' => ['estoque']])->save();
        $this->getJson('/api/v1/public/agenda/'.self::SLUG)->assertNotFound();
        $this->tenant->forceFill(['modules' => ['estoque', 'agenda']])->save();
        $this->actingAs($this->user, 'sanctum')->putJson('/api/v1/agenda/online', ['branch_id' => $this->branch->id, 'enabled' => false])->assertOk()->assertJsonPath('data.url', null);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/public/agenda/'.self::SLUG)->assertNotFound();
    }

    public function test_endereco_ja_usado_por_outra_filial_e_recusado(): void
    {
        $this->actingAs($this->user, 'sanctum')->putJson('/api/v1/agenda/online', ['branch_id' => $this->branch2->id, 'enabled' => true, 'slug' => self::SLUG])
            ->assertStatus(422)->assertJsonValidationErrors(['slug'], 'error.details');
        $this->putJson('/api/v1/agenda/online', ['branch_id' => $this->branch2->id, 'enabled' => true])->assertOk()->assertJsonPath('data.enabled', true);
    }

    public function test_lembrete_por_email_vai_uma_vez_dentro_da_antecedencia(): void
    {
        $this->bookAt('2026-12-07', '15:00')->assertCreated();                       // hoje: dentro de 24 h
        $this->bookAt('2026-12-09', '15:00')->assertCreated();                       // depois de amanhã: ainda não
        $this->bookAt('2026-12-07', '16:00', ['email' => null])->assertCreated();   // sem e-mail
        $this->artisan('erp:agenda:remind')->expectsOutput('Lembretes enviados: 1.')->assertSuccessful();
        $this->artisan('erp:agenda:remind')->expectsOutput('Lembretes enviados: 0.')->assertSuccessful();
        Notification::assertSentOnDemandTimes(AppointmentNotice::class, 3); // 2 confirmações (com e-mail) + 1 lembrete
    }
}
