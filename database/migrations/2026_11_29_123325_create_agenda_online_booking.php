<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 12B — Agenda: agendamento online pelo cliente e lembretes.
 *
 * branches.agenda_booking_slug: endereço público da agenda da filial (vazio = agendamento online desligado).
 * tenants.agenda_booking: regras do agendamento online {min_notice_minutes, max_days, cancel_until_minutes} e
 *   tenants.agenda_reminder_hours: antecedência do lembrete por e-mail (0 = sem lembrete).
 * agenda_professionals.online: aparece no agendamento online.
 * agenda_appointments: e-mail do cliente, código público (consultar/cancelar pelo link) e envio do lembrete.
 * Funções SECURITY DEFINER resolvem o link e o código antes de haver usuário (devolvem só ids), como erp_resolve_domain.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', fn (Blueprint $t) => $t->string('agenda_booking_slug', 40)->nullable()->unique());
        Schema::table('tenants', function (Blueprint $t) {
            $t->jsonb('agenda_booking')->nullable();
            $t->unsignedSmallInteger('agenda_reminder_hours')->default(24);
        });
        Schema::table('agenda_professionals', fn (Blueprint $t) => $t->boolean('online')->default(true));
        Schema::table('agenda_appointments', function (Blueprint $t) {
            $t->string('customer_email', 160)->nullable();
            $t->string('public_token', 40)->nullable()->unique();
            $t->timestamp('reminder_sent_at')->nullable();
        });

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION erp_resolve_booking(slug text) RETURNS TABLE (tenant_id uuid, branch_id uuid)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS
$$
    SELECT b.tenant_id, b.id
      FROM branches b
      JOIN tenants t ON t.id = b.tenant_id
     WHERE b.agenda_booking_slug = lower(slug)
       AND t.status = 'active' AND t.deleted_at IS NULL
       AND t.modules ? 'agenda'
     LIMIT 1
$$;
CREATE OR REPLACE FUNCTION erp_resolve_booking_token(token text) RETURNS uuid
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS
$$ SELECT a.tenant_id FROM agenda_appointments a WHERE a.public_token = token LIMIT 1 $$;
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP FUNCTION IF EXISTS erp_resolve_booking(text); DROP FUNCTION IF EXISTS erp_resolve_booking_token(text);');
        Schema::table('agenda_appointments', fn (Blueprint $t) => $t->dropColumn(['customer_email', 'public_token', 'reminder_sent_at']));
        Schema::table('agenda_professionals', fn (Blueprint $t) => $t->dropColumn('online'));
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn(['agenda_booking', 'agenda_reminder_hours']));
        Schema::table('branches', fn (Blueprint $t) => $t->dropColumn('agenda_booking_slug'));
    }
};
