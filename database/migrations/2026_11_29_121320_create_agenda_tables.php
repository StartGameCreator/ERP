<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 12A — Agenda (salões, barbearias, estética, serviços em geral; base para Clínicas e Pet).
 *
 * products.duration_minutes: duração padrão do serviço na agenda.
 * agenda_professionals: quem atende (opcionalmente ligado a um usuário), por filial, com cor na agenda.
 * agenda_professional_services: serviços que cada profissional faz (opcional: duração e preço próprios).
 * agenda_working_hours: expediente semanal (vários intervalos por dia = pausas), no fuso da empresa.
 * agenda_blocks: folgas, férias e bloqueios pontuais.
 * agenda_appointments: agendamentos (cliente, serviço, início/fim, preço, situação) e a venda gerada no atendimento.
 * tenants.agenda_slot_minutes: intervalo entre os horários oferecidos.
 */
return new class extends Migration
{
    private const TABLES = ['agenda_professionals', 'agenda_professional_services', 'agenda_working_hours', 'agenda_blocks', 'agenda_appointments'];

    public function up(): void
    {
        Schema::table('products', fn (Blueprint $t) => $t->unsignedSmallInteger('duration_minutes')->nullable());
        Schema::table('tenants', fn (Blueprint $t) => $t->unsignedSmallInteger('agenda_slot_minutes')->default(15));

        Schema::create('agenda_professionals', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('branch_id')->constrained('branches')->cascadeOnDelete();
            $t->uuid('user_id')->nullable();
            $t->string('name', 120);
            $t->string('color', 7)->default('#2563eb');
            $t->boolean('active')->default(true);
            $t->unsignedSmallInteger('position')->default(0);
            $t->timestamps();
        });
        Schema::create('agenda_professional_services', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('professional_id')->constrained('agenda_professionals')->cascadeOnDelete();
            $t->foreignUuid('product_id')->constrained('products')->cascadeOnDelete();
            $t->unsignedSmallInteger('duration_minutes')->nullable();   // vazio = a do serviço
            $t->unsignedBigInteger('price_cents')->nullable();          // vazio = o da tabela de preços
            $t->timestamps();
            $t->unique(['professional_id', 'product_id']);
        });
        Schema::create('agenda_working_hours', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('professional_id')->constrained('agenda_professionals')->cascadeOnDelete();
            $t->unsignedTinyInteger('weekday');                          // 0 = domingo … 6 = sábado
            $t->time('starts');
            $t->time('ends');
            $t->timestamps();
            $t->index(['professional_id', 'weekday']);
        });
        Schema::create('agenda_blocks', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('professional_id')->constrained('agenda_professionals')->cascadeOnDelete();
            $t->timestamp('starts_at');
            $t->timestamp('ends_at');
            $t->string('reason', 120)->nullable();
            $t->uuid('user_id')->nullable();
            $t->timestamps();
            $t->index(['professional_id', 'starts_at']);
        });
        Schema::create('agenda_appointments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('branch_id')->constrained('branches')->restrictOnDelete();
            $t->foreignUuid('professional_id')->constrained('agenda_professionals')->restrictOnDelete();
            $t->foreignUuid('product_id')->constrained('products')->restrictOnDelete();
            $t->foreignUuid('customer_id')->nullable()->constrained('people')->nullOnDelete();
            $t->string('customer_name', 120);
            $t->string('customer_phone', 20)->nullable();
            $t->timestamp('starts_at');
            $t->timestamp('ends_at');
            $t->unsignedBigInteger('price_cents');
            $t->string('status', 12)->default('booked');   // booked | confirmed | arrived | in_service | done | canceled | no_show
            $t->string('source', 10)->default('internal'); // internal | online
            $t->string('notes', 255)->nullable();
            $t->string('cancel_reason', 255)->nullable();
            $t->uuid('sales_order_id')->nullable();
            $t->uuid('user_id')->nullable();
            $t->timestamps();
            $t->index(['professional_id', 'starts_at']);
            $t->index(['branch_id', 'starts_at']);
        });

        $rule = 'app_is_platform() OR tenant_id = app_tenant_id()
            OR (app_tenant_id() IS NULL AND tenant_id IN (SELECT id FROM tenants WHERE reseller_id = app_reseller_id()))';
        foreach (self::TABLES as $table) {
            DB::unprepared("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY; CREATE POLICY {$table}_isolation ON {$table} USING ({$rule}) WITH CHECK ({$rule});");
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn('agenda_slot_minutes'));
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn('duration_minutes'));
    }
};
