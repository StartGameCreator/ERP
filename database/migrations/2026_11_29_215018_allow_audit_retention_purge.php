<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LGPD na auditoria, que continua só de inclusão:
 * - Retenção: DELETE apenas de registros mais antigos que a data informada na sessão pelo comando de retenção
 *   (SET LOCAL app.audit_purge_before = '…', no mínimo 1 ano atrás). Registros recentes seguem intocáveis.
 * - Anonimização do titular: UPDATE apenas para trocar old_values/new_values por {"redacted": true} nos registros
 *   da pessoa informada na sessão (SET LOCAL app.audit_redact_id = '<id>'). Data, autor, evento e demais colunas
 *   não mudam.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION audit_logs_immutable() RETURNS trigger AS $$
DECLARE
    limit_ts timestamptz;
BEGIN
    IF TG_OP = 'UPDATE'
       AND OLD.auditable_id::text = nullif(current_setting('app.audit_redact_id', true), '')
       AND NEW.old_values = '{"redacted": true}'::jsonb AND NEW.new_values = '{"redacted": true}'::jsonb
       AND (NEW.id, NEW.occurred_at, NEW.user_id, NEW.tenant_id, NEW.reseller_id, NEW.event, NEW.auditable_type, NEW.auditable_id, NEW.metadata, NEW.ip_address, NEW.user_agent, NEW.request_id)
           IS NOT DISTINCT FROM (OLD.id, OLD.occurred_at, OLD.user_id, OLD.tenant_id, OLD.reseller_id, OLD.event, OLD.auditable_type, OLD.auditable_id, OLD.metadata, OLD.ip_address, OLD.user_agent, OLD.request_id) THEN
        RETURN NEW;
    END IF;
    IF TG_OP = 'DELETE' THEN
        limit_ts := nullif(current_setting('app.audit_purge_before', true), '')::timestamptz;
        IF limit_ts IS NOT NULL AND limit_ts <= now() - interval '365 days' AND OLD.occurred_at < limit_ts THEN
            RETURN OLD;
        END IF;
    END IF;
    RAISE EXCEPTION 'audit_logs é append-only (% bloqueado)', TG_OP;
END;
$$ LANGUAGE plpgsql;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION audit_logs_immutable() RETURNS trigger AS $$
BEGIN
    RAISE EXCEPTION 'audit_logs é append-only (% bloqueado)', TG_OP;
END;
$$ LANGUAGE plpgsql;
SQL);
    }
};
