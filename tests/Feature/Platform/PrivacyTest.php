<?php

namespace Tests\Feature\Platform;

use App\Modules\Agenda\Models\Appointment;
use App\Modules\MasterData\Models\Person;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\TradeScenario;
use Tests\TestCase;

/** LGPD (ADR 0029): relatório do titular, anonimização (inclusive no histórico da auditoria) e retenção de dados técnicos. */
class PrivacyTest extends TestCase
{
    use RefreshDatabase, TradeScenario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTrade(['people.view', 'people.manage']);
        $this->actingAs($this->user, 'sanctum');
    }

    private function maria(): Person
    {
        $id = $this->postJson('/api/v1/people', ['kind' => 'individual', 'name' => 'Maria Souza', 'document' => '52998224725', 'roles' => ['customer'],
            'email' => 'maria@example.com', 'phone' => '11977776666', 'street' => 'Rua das Flores', 'city' => 'São Paulo', 'state' => 'SP'])->assertCreated()->json('data.id');

        return Person::withoutGlobalScopes()->findOrFail($id);
    }

    public function test_relatorio_do_titular_traz_os_dados_e_fica_na_auditoria(): void
    {
        $maria = $this->maria();
        $report = $this->getJson("/api/v1/people/{$maria->id}/privacy-export")->assertOk()->json('data');
        $this->assertSame(['Maria Souza', '52998224725', 'maria@example.com'], [$report['titular']['name'], $report['titular']['document'], $report['titular']['email']]);
        $this->assertSame([[], [], null], [$report['vendas'], $report['agendamentos'], $report['paciente']]);
        $this->assertSame(1, DB::table('audit_logs')->where('event', 'privacy.exported')->count());

        $viewer = $this->tenantUser($this->tenant, ['people.view']);
        $this->actingAs($viewer, 'sanctum')->getJson("/api/v1/people/{$maria->id}/privacy-export")->assertForbidden();
    }

    public function test_anonimiza_o_titular_e_o_historico_dele_na_auditoria(): void
    {
        $maria = $this->maria();
        $this->putJson("/api/v1/people/{$maria->id}", ['kind' => 'individual', 'name' => 'Maria Souza Lima', 'roles' => ['customer']])->assertOk();
        $this->assertGreaterThanOrEqual(2, DB::table('audit_logs')->where('auditable_id', $maria->id)->count());
        $this->assertTrue(DB::table('audit_logs')->where('auditable_id', $maria->id)->get()->contains(fn ($l) => str_contains((string) $l->new_values, 'Maria')));
        DB::table('agenda_appointments')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'customer_id' => $maria->id,
            'customer_name' => 'Maria Souza', 'customer_phone' => '11977776666', 'customer_email' => 'maria@example.com', 'product_id' => $this->bolo->id,
            'professional_id' => $this->professional(), 'starts_at' => now(), 'ends_at' => now()->addHour(), 'price_cents' => 100, 'created_at' => now(), 'updated_at' => now()]);

        $this->postJson("/api/v1/people/{$maria->id}/anonymize", ['reason' => 'Pedido da titular por e-mail'])->assertStatus(422)->assertJsonValidationErrors(['confirm'], 'error.details');
        $this->postJson("/api/v1/people/{$maria->id}/anonymize", ['reason' => 'Pedido da titular por e-mail', 'confirm' => true])->assertOk()->assertJsonPath('data.active', false);

        $maria->refresh();
        $this->assertStringStartsWith('Titular anonimizado', $maria->name);
        $this->assertSame([null, null, null, null], [$maria->document, $maria->email, $maria->phone, $maria->street]);
        $appointment = Appointment::withoutGlobalScopes()->where('customer_id', $maria->id)->sole();
        $this->assertSame([$maria->name, null, null], [$appointment->customer_name, $appointment->customer_phone, $appointment->customer_email]);
        $history = DB::table('audit_logs')->where('auditable_id', $maria->id)->get();
        $this->assertFalse($history->contains(fn ($l) => str_contains((string) $l->old_values.$l->new_values, 'Maria')));
        $this->assertSame(1, DB::table('audit_logs')->where('event', 'privacy.anonymized')->count());

        // Fora da anonimização, a auditoria continua imutável.
        $this->expectException(QueryException::class);
        DB::table('audit_logs')->where('auditable_id', $maria->id)->update(['event' => 'x']);
    }

    public function test_empresa_nao_e_anonimizada(): void
    {
        $company = Person::factory()->create(['tenant_id' => $this->tenant->id, 'kind' => 'company']);
        $this->postJson("/api/v1/people/{$company->id}/anonymize", ['reason' => 'teste de recusa', 'confirm' => true])->assertStatus(422)->assertJsonValidationErrors(['person'], 'error.details');
    }

    public function test_retencao_apaga_so_o_que_venceu(): void
    {
        $old = (string) Str::uuid();
        $recent = (string) Str::uuid();
        foreach ([[$old, now()->subYears(6)], [$recent, now()->subMonths(2)]] as [$id, $when]) {
            DB::table('audit_logs')->insert(['id' => $id, 'occurred_at' => $when, 'event' => 'teste', 'tenant_id' => $this->tenant->id]);
        }
        DB::table('notifications')->insert([
            ['id' => (string) Str::uuid(), 'type' => 'x', 'notifiable_type' => 'u', 'notifiable_id' => $this->user->id, 'data' => '{}', 'read_at' => now()->subDays(200), 'created_at' => now()->subDays(210), 'updated_at' => now()],
            ['id' => (string) Str::uuid(), 'type' => 'x', 'notifiable_type' => 'u', 'notifiable_id' => $this->user->id, 'data' => '{}', 'read_at' => null, 'created_at' => now()->subDays(400), 'updated_at' => now()],
        ]);

        $this->artisan('erp:retention:purge --dry-run')->expectsOutput('auditoria: 1')->assertSuccessful();
        $this->assertTrue(DB::table('audit_logs')->where('id', $old)->exists());
        $this->artisan('erp:retention:purge')->expectsOutput('auditoria: 1')->expectsOutput('notificações lidas: 1')->assertSuccessful();
        $this->assertFalse(DB::table('audit_logs')->where('id', $old)->exists());
        $this->assertTrue(DB::table('audit_logs')->where('id', $recent)->exists());
        $this->assertSame(1, DB::table('notifications')->count()); // a não lida fica

        // Registro recente continua protegido mesmo com a data de corte na sessão.
        DB::select("SELECT set_config('app.audit_purge_before', ?, true)", [now()->toIso8601String()]);
        $this->expectException(QueryException::class);
        DB::table('audit_logs')->where('id', $recent)->delete();
    }

    private function professional(): string
    {
        $id = (string) Str::uuid();
        DB::table('agenda_professionals')->insert(['id' => $id, 'tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'name' => 'Pro', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }
}
