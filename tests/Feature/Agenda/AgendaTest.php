<?php

namespace Tests\Feature\Agenda;

use App\Modules\Agenda\Models\Appointment;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\MasterData\Models\PaymentMethod;
use App\Modules\MasterData\Models\Product;
use App\Modules\Trade\Models\SalesOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\TradeScenario;
use Tests\TestCase;

/**
 * Agenda (12A): segunda-feira 07/12/2026, fuso de São Paulo. Expediente 9h–12h e 13h–18h, intervalo de 15 min.
 * Corte: 30 min, R$ 40. Barba: 30 min no cadastro, mas 20 min e R$ 25 para este profissional.
 */
class AgendaTest extends TestCase
{
    use RefreshDatabase, TradeScenario;

    private Product $cut;

    private Product $beard;

    private string $pro;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-07 08:00', 'America/Sao_Paulo')->utc());
        $this->setUpTrade(['agenda.book', 'agenda.manage', 'cash.operate', 'finance.view']);
        $this->tenant->forceFill(['modules' => ['estoque', 'financeiro', 'agenda'], 'timezone' => 'America/Sao_Paulo'])->save();
        $this->actingAs($this->user, 'sanctum');
        $un = $this->bolo->unit_id;
        $this->cut = Product::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'service', 'code' => 'CORTE', 'name' => 'Corte', 'unit_id' => $un, 'price_cents' => 40_00]);
        $this->beard = Product::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'service', 'code' => 'BARBA', 'name' => 'Barba', 'unit_id' => $un, 'price_cents' => 30_00]);
        $this->putJson("/api/v1/agenda/services/{$this->cut->id}/duration", ['duration_minutes' => 30])->assertOk();

        $this->pro = $this->postJson('/api/v1/agenda/professionals', ['branch_id' => $this->branch->id, 'name' => 'Carlos'])->assertCreated()->json('data.id');
        $this->putJson("/api/v1/agenda/professionals/{$this->pro}/hours", ['hours' => [
            ['weekday' => 1, 'starts' => '09:00', 'ends' => '12:00'], ['weekday' => 1, 'starts' => '13:00', 'ends' => '18:00'],
        ]])->assertOk();
        $this->putJson("/api/v1/agenda/professionals/{$this->pro}/services", ['services' => [
            ['product_id' => $this->cut->id], ['product_id' => $this->beard->id, 'duration_minutes' => 20, 'price_cents' => 25_00],
        ]])->assertOk()->assertJsonCount(2, 'data.services');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function at(string $time): string
    {
        return Carbon::parse("2026-12-07 {$time}", 'America/Sao_Paulo')->toIso8601String();
    }

    /** @return list<string> horários livres em HH:MM (São Paulo) */
    private function free(Product $service): array
    {
        $slots = $this->getJson("/api/v1/agenda/availability?professional_id={$this->pro}&product_id={$service->id}&date=2026-12-07")->assertOk()->json('data.slots');

        return array_map(fn ($s) => Carbon::parse($s)->setTimezone('America/Sao_Paulo')->format('H:i'), $slots);
    }

    private function book(string $time, Product $service, array $extra = []): TestResponse
    {
        return $this->postJson('/api/v1/agenda/appointments', ['professional_id' => $this->pro, 'product_id' => $service->id, 'starts_at' => $this->at($time), 'customer_name' => 'João'] + $extra);
    }

    public function test_horarios_livres_respeitam_expediente_agendamentos_e_bloqueios(): void
    {
        $free = $this->free($this->cut);
        $this->assertSame(30, count($free)); // 09:00–11:30 (11) + 13:00–17:30 (19)
        $this->assertSame(['09:00', '11:30', '13:00', '17:30'], [$free[0], $free[10], $free[11], $free[29]]);

        $this->book('09:00', $this->cut)->assertCreated()->assertJsonPath('data.price_cents', 40_00)->assertJsonPath('data.status', 'booked');
        $this->book('09:15', $this->cut)->assertStatus(422)->assertJsonValidationErrors(['starts_at' => 'Carlos já está ocupado(a) das 09:00 às 09:30.'], 'error.details');
        $this->assertNotContains('09:15', $this->free($this->cut));
        $this->assertContains('09:30', $this->free($this->cut));

        // Barba deste profissional: 20 min, R$ 25 — cabe às 11:40.
        $this->assertContains('11:30', $this->free($this->beard));
        $this->book('11:45', $this->beard)->assertStatus(422); // 11:45–12:05 passa do expediente
        $this->book('11:45', $this->beard, ['outside_hours' => true])->assertCreated()->assertJsonPath('data.price_cents', 25_00);

        $this->postJson("/api/v1/agenda/professionals/{$this->pro}/blocks", ['starts_at' => $this->at('14:00'), 'ends_at' => $this->at('15:00'), 'reason' => 'Médico'])->assertCreated();
        $free = $this->free($this->cut);
        $this->assertSame([], array_values(array_intersect(['13:45', '14:00', '14:30', '14:45'], $free)));
        $this->assertContains('15:00', $free);

        // Domingo não tem expediente; serviço que ele não faz é recusado.
        $this->assertSame([], $this->getJson("/api/v1/agenda/availability?professional_id={$this->pro}&product_id={$this->cut->id}&date=2026-12-06")->json('data.slots'));
        $other = Product::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'service', 'name' => 'Luzes', 'unit_id' => $this->bolo->unit_id]);
        $this->book('16:00', $other)->assertStatus(422)->assertJsonValidationErrors(['product_id'], 'error.details');
    }

    public function test_atendimento_segue_a_situacao_e_fecha_no_caixa_como_venda(): void
    {
        $cut = $this->book('10:00', $this->cut, ['customer_id' => $this->customer->id])->assertCreated()->json('data');
        $beard = $this->book('10:30', $this->beard, ['customer_id' => $this->customer->id])->assertCreated()->json('data');
        $this->assertSame('Ana Cliente', $cut['customer_name']);

        $this->postJson("/api/v1/agenda/appointments/{$cut['id']}/status", ['status' => 'in_service'])->assertStatus(422);
        foreach (['confirmed', 'arrived', 'in_service'] as $status) {
            $this->postJson("/api/v1/agenda/appointments/{$cut['id']}/status", ['status' => $status])->assertOk()->assertJsonPath('data.status', $status);
        }
        $this->putJson("/api/v1/agenda/appointments/{$cut['id']}", ['professional_id' => $this->pro, 'product_id' => $this->cut->id, 'starts_at' => $this->at('15:00')])->assertStatus(422);

        $day = $this->getJson("/api/v1/agenda/day?branch_id={$this->branch->id}&date=2026-12-07")->assertOk()->json('data');
        $this->assertSame([['Corte', 'in_service'], ['Barba', 'booked']], array_map(fn ($a) => [$a['service'], $a['status']], $day['professionals'][0]['appointments']));
        $this->assertCount(2, $day['professionals'][0]['hours']);

        $cash = FinancialAccount::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('type', 'cash')->sole();
        $session = $this->postJson('/api/v1/finance/cash-sessions', ['account_id' => $cash->id])->assertCreated()->json('data.id');
        $money = PaymentMethod::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('type', 'cash')->sole();
        $pay = fn (int $amount) => $this->postJson('/api/v1/agenda/checkout', ['appointment_ids' => [$cut['id'], $beard['id']], 'cash_session_id' => $session,
            'payments' => [['payment_method_id' => $money->id, 'amount_cents' => $amount]]]);
        $pay(40_00)->assertStatus(422);
        $order = SalesOrder::withoutGlobalScopes()->with('items')->findOrFail($pay(70_00)->assertCreated()->assertJsonPath('data.change_cents', 5_00)->json('data.order_id'));
        $this->assertSame([65_00, $this->customer->id], [$order->total_cents, $order->customer_id]);
        $this->assertEqualsCanonicalizing(['Corte', 'Barba'], $order->items->pluck('description')->all());
        $this->assertSame(['done', 'done'], Appointment::withoutGlobalScopes()->whereIn('id', [$cut['id'], $beard['id']])->pluck('status')->all());
        $this->assertSame([$order->id], Appointment::withoutGlobalScopes()->whereIn('id', [$cut['id'], $beard['id']])->distinct()->pluck('sales_order_id')->all());
        $pay(65_00)->assertStatus(422);
    }

    public function test_cancelar_exige_motivo_e_libera_o_horario(): void
    {
        $a = $this->book('09:00', $this->cut)->json('data');
        $this->postJson("/api/v1/agenda/appointments/{$a['id']}/status", ['status' => 'canceled'])->assertStatus(422)->assertJsonValidationErrors(['reason'], 'error.details');
        $this->postJson("/api/v1/agenda/appointments/{$a['id']}/status", ['status' => 'canceled', 'reason' => 'cliente desmarcou'])->assertOk();
        $this->assertContains('09:00', $this->free($this->cut));
        $b = $this->book('09:00', $this->cut)->assertCreated()->json('data');
        $this->postJson("/api/v1/agenda/appointments/{$b['id']}/status", ['status' => 'no_show'])->assertOk();
        $this->postJson("/api/v1/agenda/appointments/{$b['id']}/status", ['status' => 'confirmed'])->assertStatus(422);
        $this->postJson('/api/v1/agenda/appointments', ['professional_id' => $this->pro, 'product_id' => $this->cut->id, 'starts_at' => $this->at('10:00')])
            ->assertStatus(422)->assertJsonValidationErrors(['customer_name'], 'error.details');
    }

    public function test_acesso_exige_modulo_e_permissao(): void
    {
        $clerk = $this->tenantUser($this->tenant, ['agenda.book']);
        $this->actingAs($clerk, 'sanctum')->getJson("/api/v1/agenda/day?branch_id={$this->branch->id}&date=2026-12-07")->assertOk();
        $this->getJson("/api/v1/agenda/professionals?branch_id={$this->branch->id}")->assertForbidden();
        $this->tenant->forceFill(['modules' => ['estoque']])->save();
        $this->getJson("/api/v1/agenda/day?branch_id={$this->branch->id}&date=2026-12-07")->assertForbidden();
    }
}
