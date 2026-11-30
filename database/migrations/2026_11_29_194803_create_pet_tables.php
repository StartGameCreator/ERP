<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 14 — Pet: pets e tutores, carteira de vacinação com lembretes, prontuário veterinário e o pet no agendamento
 * (banho, tosa, consulta), com a situação "pronto para buscar".
 *
 * pets: animal ligado ao tutor (pessoa do cadastro): espécie, raça, sexo, nascimento, castrado, pelagem, microchip,
 *   peso atual, alergias e observações; falecimento registrado (o histórico fica).
 * pet_records: prontuário (consulta, vacina, vermífugo, exame, cirurgia, receita, banho/tosa, anotação). Só inclusão.
 *   Vacinas/vermífugos guardam o lote e a próxima dose; o lembrete ao tutor é enviado uma vez (reminder_sent_at).
 * agenda_appointments.pet_id: o pet atendido; agenda_appointments.ready_at: quando ficou pronto para buscar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pets', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('tutor_id')->constrained('people')->restrictOnDelete();
            $t->string('name', 80);
            $t->string('species', 10);                    // dog | cat | bird | rodent | reptile | other
            $t->string('breed', 80)->nullable();
            $t->string('sex', 6)->nullable();             // male | female
            $t->date('birth_date')->nullable();
            $t->boolean('neutered')->default(false);
            $t->string('color', 60)->nullable();
            $t->string('size', 6)->nullable();            // small | medium | large | giant
            $t->string('microchip', 20)->nullable();
            $t->decimal('weight_kg', 6, 2)->nullable();
            $t->string('allergies', 500)->nullable();
            $t->string('notes', 2000)->nullable();
            $t->date('deceased_on')->nullable();
            $t->timestamps();
            $t->index(['tenant_id', 'tutor_id']);
        });
        Schema::create('pet_records', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('pet_id')->constrained('pets')->restrictOnDelete();
            $t->foreignUuid('professional_id')->nullable()->constrained('agenda_professionals')->nullOnDelete();
            $t->foreignUuid('appointment_id')->nullable()->constrained('agenda_appointments')->nullOnDelete();
            $t->string('kind', 12);                       // consultation | vaccine | deworming | exam | surgery | prescription | grooming | note
            $t->date('performed_on');
            $t->jsonb('body');                            // {text, title?, items?, weight_kg?, product?, batch?}
            $t->date('next_due_on')->nullable();          // próxima dose (vacina/vermífugo)
            $t->timestamp('reminder_sent_at')->nullable();
            $t->jsonb('signature');                       // {name, council}
            $t->uuid('author_id');
            $t->timestamp('created_at');
            $t->index(['pet_id', 'performed_on']);
            $t->index(['tenant_id', 'next_due_on']);
        });
        Schema::table('agenda_appointments', function (Blueprint $t) {
            $t->foreignUuid('pet_id')->nullable()->constrained('pets')->nullOnDelete();
            $t->timestamp('ready_at')->nullable();
        });

        $rule = 'app_is_platform() OR tenant_id = app_tenant_id()
            OR (app_tenant_id() IS NULL AND tenant_id IN (SELECT id FROM tenants WHERE reseller_id = app_reseller_id()))';
        foreach (['pets', 'pet_records'] as $table) {
            DB::unprepared("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY; CREATE POLICY {$table}_isolation ON {$table} USING ({$rule}) WITH CHECK ({$rule});");
        }
    }

    public function down(): void
    {
        Schema::table('agenda_appointments', fn (Blueprint $t) => $t->dropConstrainedForeignId('pet_id'));
        Schema::table('agenda_appointments', fn (Blueprint $t) => $t->dropColumn('ready_at'));
        Schema::dropIfExists('pet_records');
        Schema::dropIfExists('pets');
    }
};
