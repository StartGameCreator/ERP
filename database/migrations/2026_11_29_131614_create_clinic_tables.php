<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 13A — Clínicas: ficha do paciente e prontuário eletrônico.
 *
 * agenda_professionals: conselho (CRM, CRO, CRP…), número, UF e especialidade (vão nos documentos impressos).
 * clinic_patients: ficha clínica ligada à pessoa do cadastro (people); dados de saúde CRIPTOGRAFADOS (APP_KEY).
 * clinic_records: prontuário — anamnese, evolução, receita, atestado, pedido de exame e adendo. Imutável: não há
 *   alteração nem exclusão; correção é um adendo que aponta para o registro original. Conteúdo criptografado e
 *   assinatura (nome, conselho) congelada no momento do registro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agenda_professionals', function (Blueprint $t) {
            $t->string('council', 10)->nullable();        // CRM, CRO, CRP, CREFITO, COREN, CRN…
            $t->string('council_number', 20)->nullable();
            $t->string('council_uf', 2)->nullable();
            $t->string('specialty', 80)->nullable();
        });
        Schema::create('clinic_patients', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('person_id')->constrained('people')->restrictOnDelete();
            $t->date('birth_date')->nullable();
            $t->string('sex', 10)->nullable();             // female | male | other
            $t->string('social_name', 120)->nullable();
            $t->string('blood_type', 3)->nullable();
            $t->text('allergies')->nullable();             // criptografado
            $t->text('conditions')->nullable();            // criptografado
            $t->text('medications')->nullable();           // criptografado
            $t->text('emergency_contact')->nullable();     // criptografado (json)
            $t->text('notes')->nullable();                 // criptografado
            $t->timestamps();
            $t->unique(['tenant_id', 'person_id']);
        });
        Schema::create('clinic_records', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('patient_id')->constrained('clinic_patients')->restrictOnDelete();
            $t->foreignUuid('professional_id')->nullable()->constrained('agenda_professionals')->nullOnDelete();
            $t->foreignUuid('appointment_id')->nullable()->constrained('agenda_appointments')->nullOnDelete();
            $t->uuid('amends_id')->nullable();
            $t->string('kind', 20);                        // anamnesis | evolution | prescription | certificate | exam_request | addendum
            $t->text('body');                              // criptografado (json)
            $t->text('signature');                         // criptografado (json): nome, conselho, especialidade
            $t->uuid('author_id');
            $t->timestamp('created_at');
            $t->index(['patient_id', 'created_at']);
        });
        Schema::table('clinic_records', fn (Blueprint $t) => $t->foreign('amends_id')->references('id')->on('clinic_records')->restrictOnDelete());

        $rule = 'app_is_platform() OR tenant_id = app_tenant_id()
            OR (app_tenant_id() IS NULL AND tenant_id IN (SELECT id FROM tenants WHERE reseller_id = app_reseller_id()))';
        foreach (['clinic_patients', 'clinic_records'] as $table) {
            DB::unprepared("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY; CREATE POLICY {$table}_isolation ON {$table} USING ({$rule}) WITH CHECK ({$rule});");
        }
        // Prontuário imutável também no banco: UPDATE/DELETE são recusados. Expurgo legal (LGPD, prazo de guarda vencido)
        // só com a sessão marcada de propósito: SET app.allow_record_purge = 'on'.
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION clinic_records_immutable() RETURNS trigger LANGUAGE plpgsql AS
$$ BEGIN
    IF coalesce(current_setting('app.allow_record_purge', true), '') = 'on' THEN
        RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
    END IF;
    RAISE EXCEPTION 'Registro de prontuário não pode ser alterado nem excluído: registre um adendo.';
END $$;
CREATE TRIGGER clinic_records_no_change BEFORE UPDATE OR DELETE ON clinic_records FOR EACH ROW EXECUTE FUNCTION clinic_records_immutable();
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_records');
        DB::unprepared('DROP FUNCTION IF EXISTS clinic_records_immutable();');
        Schema::dropIfExists('clinic_patients');
        Schema::table('agenda_professionals', fn (Blueprint $t) => $t->dropColumn(['council', 'council_number', 'council_uf', 'specialty']));
    }
};
