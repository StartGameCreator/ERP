<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Trilha de auditoria append-only. Sem chaves estrangeiras de propósito:
 * os registros devem sobreviver à remoção de usuários/empresas.
 * Um trigger do PostgreSQL bloqueia UPDATE e DELETE.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->timestampTz('occurred_at')->useCurrent();
            $t->uuid('user_id')->nullable();
            $t->uuid('tenant_id')->nullable();
            $t->uuid('reseller_id')->nullable();
            $t->string('event', 100);
            $t->string('auditable_type')->nullable();
            $t->string('auditable_id', 64)->nullable();
            $t->jsonb('old_values')->nullable();
            $t->jsonb('new_values')->nullable();
            $t->jsonb('metadata')->nullable();
            $t->string('ip_address', 45)->nullable();
            $t->string('user_agent', 512)->nullable();
            $t->string('request_id', 64)->nullable();

            $t->index('occurred_at');
            $t->index(['tenant_id', 'occurred_at']);
            $t->index(['reseller_id', 'occurred_at']);
            $t->index(['user_id', 'occurred_at']);
            $t->index(['auditable_type', 'auditable_id']);
            $t->index('event');
        });

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION audit_logs_immutable() RETURNS trigger AS $$
BEGIN
    RAISE EXCEPTION 'audit_logs é append-only (% bloqueado)', TG_OP;
END;
$$ LANGUAGE plpgsql;
SQL);
        DB::unprepared('CREATE TRIGGER audit_logs_no_change BEFORE UPDATE OR DELETE ON audit_logs FOR EACH ROW EXECUTE FUNCTION audit_logs_immutable()');
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        DB::unprepared('DROP FUNCTION IF EXISTS audit_logs_immutable()');
    }
};
