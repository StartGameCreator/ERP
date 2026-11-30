<?php

namespace Tests\Feature\Clinic;

use App\Modules\Agenda\Models\Appointment;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Clinic\Models\Patient;
use App\Modules\MasterData\Models\Product;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\TradeScenario;
use Tests\TestCase;

/** Clínicas 13A: ficha do paciente (saúde criptografada e restrita), prontuário imutável com adendos, assinatura e auditoria. */
class ClinicTest extends TestCase
{
    use RefreshDatabase, TradeScenario;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-07 08:00', 'America/Sao_Paulo')->utc());
        $this->setUpTrade(['clinic.patients', 'clinic.records', 'agenda.book', 'agenda.manage']);
        $this->tenant->forceFill(['modules' => ['agenda', 'clinicas'], 'timezone' => 'America/Sao_Paulo'])->save();
        $this->actingAs($this->user, 'sanctum');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function patient(): array
    {
        return $this->postJson('/api/v1/clinic/patients', ['name' => 'Maria Silva', 'document' => '529.982.247-25', 'phone' => '11977776666', 'birth_date' => '1980-05-10',
            'sex' => 'female', 'allergies' => 'Dipirona', 'conditions' => 'Hipertensão', 'emergency_contact' => ['name' => 'João', 'phone' => '11911112222']])->assertCreated()->json('data');
    }

    public function test_ficha_guarda_saude_criptografada_e_so_mostra_para_o_prontuario(): void
    {
        $p = $this->patient();
        $this->assertSame(['Maria Silva', '52998224725', 'Dipirona', 'João'], [$p['name'], $p['document'], $p['health']['allergies'], $p['health']['emergency_contact']['name']]);
        $raw = DB::table('clinic_patients')->where('id', $p['id'])->value('allergies');
        $this->assertStringNotContainsString('Dipirona', $raw);
        $this->assertSame('Dipirona', Patient::withoutGlobalScopes()->find($p['id'])->allergies);
        $this->assertSame(['Maria Silva'], array_column($this->getJson('/api/v1/clinic/patients?q=5299')->assertOk()->json('data'), 'name'));
        $this->postJson('/api/v1/clinic/patients', ['name' => 'Outra', 'document' => '52998224725'])->assertStatus(422)->assertJsonValidationErrors(['document'], 'error.details');

        // Recepção: vê e edita a ficha, mas não os dados de saúde (nem consegue alterá-los).
        $reception = $this->tenantUser($this->tenant, ['clinic.patients']);
        $this->actingAs($reception, 'sanctum')->getJson("/api/v1/clinic/patients/{$p['id']}")->assertOk()->assertJsonPath('data.health', null);
        $this->putJson("/api/v1/clinic/patients/{$p['id']}", ['phone' => '11900000000', 'allergies' => 'nenhuma'])->assertOk()->assertJsonPath('data.phone', '11900000000');
        $this->assertSame('Dipirona', Patient::withoutGlobalScopes()->find($p['id'])->allergies);
        $this->getJson("/api/v1/clinic/patients/{$p['id']}/records")->assertForbidden();
    }

    public function test_prontuario_assinado_imutavel_com_adendo_e_acesso_auditado(): void
    {
        $p = $this->patient();
        $pro = $this->postJson('/api/v1/agenda/professionals', ['branch_id' => $this->branch->id, 'name' => 'Dra. Ana', 'user_id' => $this->user->id])->assertCreated()->json('data.id');
        $this->patchJson("/api/v1/agenda/professionals/{$pro}", ['council' => 'CRM', 'council_number' => '12345', 'council_uf' => 'SP', 'specialty' => 'Clínica médica'])->assertOk();

        $this->postJson("/api/v1/clinic/patients/{$p['id']}/records", ['kind' => 'evolution', 'body' => ['text' => '  ']])->assertStatus(422)->assertJsonValidationErrors(['body'], 'error.details');
        $evolution = $this->postJson("/api/v1/clinic/patients/{$p['id']}/records", ['kind' => 'evolution', 'body' => ['text' => 'PA 14x9. Mantém losartana.']])->assertCreated()->json('data');
        $this->assertSame(['name' => 'Dra. Ana', 'council' => 'CRM 12345/SP', 'specialty' => 'Clínica médica'], $evolution['signature']);
        $prescription = $this->postJson("/api/v1/clinic/patients/{$p['id']}/records", ['kind' => 'prescription', 'body' => ['items' => [
            ['medication' => 'Losartana 50 mg', 'dosage' => '30 comprimidos', 'instructions' => '1 comprimido ao dia'], ['medication' => ''],
        ]]])->assertCreated()->json('data');
        $this->assertCount(1, $prescription['body']['items']);

        $addendum = $this->postJson("/api/v1/clinic/patients/{$p['id']}/records", ['kind' => 'addendum', 'amends_id' => $evolution['id'], 'body' => ['text' => 'Correção: PA 13x9.']])
            ->assertCreated()->json('data');
        $this->postJson("/api/v1/clinic/patients/{$p['id']}/records", ['kind' => 'addendum', 'amends_id' => $addendum['id'], 'body' => ['text' => 'x']])->assertStatus(422);

        $timeline = $this->getJson("/api/v1/clinic/patients/{$p['id']}/records")->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['evolution', 'prescription', 'addendum'], array_column($timeline, 'kind'));
        $this->assertStringNotContainsString('losartana', (string) DB::table('clinic_records')->where('id', $evolution['id'])->value('body'));

        $print = $this->getJson("/api/v1/clinic/records/{$prescription['id']}")->assertOk()->json('data');
        $this->assertSame(['Maria Silva', 'Losartana 50 mg'], [$print['patient']['name'], $print['body']['items'][0]['medication']]);
        $this->assertGreaterThanOrEqual(3, AuditLog::withoutGlobalScopes()->where('event', 'clinic_record.viewed')->count());

        // Nem a aplicação consegue alterar ou apagar o registro.
        $this->expectException(QueryException::class);
        DB::table('clinic_records')->where('id', $evolution['id'])->update(['kind' => 'anamnesis']);
    }

    public function test_abrir_prontuario_pelo_agendamento_cria_e_reaproveita_o_paciente(): void
    {
        $service = Product::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'service', 'name' => 'Consulta', 'unit_id' => $this->bolo->unit_id, 'price_cents' => 200_00]);
        $pro = $this->postJson('/api/v1/agenda/professionals', ['branch_id' => $this->branch->id, 'name' => 'Dra. Ana'])->json('data.id');
        $this->putJson("/api/v1/agenda/professionals/{$pro}/services", ['services' => [['product_id' => $service->id]]])->assertOk();
        $appointment = $this->postJson('/api/v1/agenda/appointments', ['professional_id' => $pro, 'product_id' => $service->id, 'customer_name' => 'Pedro Novo',
            'customer_phone' => '11955554444', 'starts_at' => Carbon::parse('2026-12-07 10:00', 'America/Sao_Paulo')->toIso8601String()])->assertCreated()->json('data');

        $first = $this->postJson("/api/v1/clinic/appointments/{$appointment['id']}/patient")->assertOk()->json('data.patient_id');
        $this->assertSame($first, $this->postJson("/api/v1/clinic/appointments/{$appointment['id']}/patient")->json('data.patient_id'));
        $patient = $this->getJson("/api/v1/clinic/patients/{$first}")->assertOk()->json('data');
        $this->assertSame(['Pedro Novo', '11955554444', ['Consulta']], [$patient['name'], $patient['phone'], array_column($patient['appointments'], 'service')]);
        $this->assertNotNull(Appointment::withoutGlobalScopes()->find($appointment['id'])->customer_id);

        $this->postJson("/api/v1/clinic/patients/{$first}/records", ['kind' => 'certificate', 'appointment_id' => $appointment['id'], 'body' => ['days' => 2, 'cid' => 'J11']])
            ->assertCreated()->assertJsonPath('data.signature.name', 'Dra. Ana')->assertJsonPath('data.body.days', 2);
    }

    public function test_sem_modulo_clinicas_nao_acessa(): void
    {
        $this->tenant->forceFill(['modules' => ['agenda']])->save();
        $this->getJson('/api/v1/clinic/patients')->assertForbidden();
    }
}
