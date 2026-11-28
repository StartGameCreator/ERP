<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Isolamento no banco (PostgreSQL Row Level Security) — segunda camada, além dos escopos do Eloquent.
 *
 * O contexto vem de variáveis de sessão definidas pela aplicação a cada requisição
 * (App\Modules\Tenants\Support\TenantContext): app.tenant_id, app.reseller_id e app.is_platform.
 * Sem variáveis definidas, nada é visível. O dono das tabelas (que roda as migrations) e
 * superusuários ignoram o RLS; a aplicação deve conectar com um papel restrito (erp:db:app-role).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION app_is_platform() RETURNS boolean LANGUAGE sql STABLE AS
$$ SELECT coalesce(current_setting('app.is_platform', true), '') = 'on' $$;

CREATE OR REPLACE FUNCTION app_tenant_id() RETURNS uuid LANGUAGE sql STABLE AS
$$ SELECT nullif(current_setting('app.tenant_id', true), '')::uuid $$;

CREATE OR REPLACE FUNCTION app_reseller_id() RETURNS uuid LANGUAGE sql STABLE AS
$$ SELECT nullif(current_setting('app.reseller_id', true), '')::uuid $$;

-- Resolve o revendedor pelo domínio antes de haver usuário (requisição anônima).
-- SECURITY DEFINER: lê resellers/domains com os direitos do dono, devolvendo só o id.
CREATE OR REPLACE FUNCTION erp_resolve_domain(host text) RETURNS uuid
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS
$$
    SELECT r.id
      FROM domains d
      JOIN resellers r ON r.id = d.reseller_id
     WHERE d.hostname = lower(host)
       AND d.verified_at IS NOT NULL
       AND r.status = 'active'
       AND r.deleted_at IS NULL
     LIMIT 1
$$;

ALTER TABLE resellers ENABLE ROW LEVEL SECURITY;
CREATE POLICY resellers_isolation ON resellers
    USING (app_is_platform() OR id = app_reseller_id())
    WITH CHECK (app_is_platform() OR id = app_reseller_id());

ALTER TABLE tenants ENABLE ROW LEVEL SECURITY;
CREATE POLICY tenants_isolation ON tenants
    USING (app_is_platform() OR id = app_tenant_id() OR (app_tenant_id() IS NULL AND reseller_id = app_reseller_id()))
    WITH CHECK (app_is_platform() OR id = app_tenant_id() OR (app_tenant_id() IS NULL AND reseller_id = app_reseller_id()));

ALTER TABLE branches ENABLE ROW LEVEL SECURITY;
CREATE POLICY branches_isolation ON branches
    USING (app_is_platform() OR tenant_id = app_tenant_id()
           OR (app_tenant_id() IS NULL AND tenant_id IN (SELECT id FROM tenants WHERE reseller_id = app_reseller_id())))
    WITH CHECK (app_is_platform() OR tenant_id = app_tenant_id()
           OR (app_tenant_id() IS NULL AND tenant_id IN (SELECT id FROM tenants WHERE reseller_id = app_reseller_id())));

-- Domínios e marcas: leitura pública (hostname e identidade visual são públicos); escrita só do próprio revendedor.
ALTER TABLE domains ENABLE ROW LEVEL SECURITY;
CREATE POLICY domains_read ON domains FOR SELECT USING (true);
CREATE POLICY domains_write ON domains FOR ALL
    USING (app_is_platform() OR reseller_id = app_reseller_id())
    WITH CHECK (app_is_platform() OR reseller_id = app_reseller_id());

ALTER TABLE brands ENABLE ROW LEVEL SECURITY;
CREATE POLICY brands_read ON brands FOR SELECT USING (true);
CREATE POLICY brands_write ON brands FOR ALL
    USING (app_is_platform() OR reseller_id = app_reseller_id())
    WITH CHECK (app_is_platform() OR reseller_id = app_reseller_id());

-- Auditoria: gravação sempre permitida (append-only por trigger); leitura isolada.
ALTER TABLE audit_logs ENABLE ROW LEVEL SECURITY;
CREATE POLICY audit_logs_insert ON audit_logs FOR INSERT WITH CHECK (true);
CREATE POLICY audit_logs_read ON audit_logs FOR SELECT
    USING (app_is_platform() OR tenant_id = app_tenant_id() OR (app_tenant_id() IS NULL AND reseller_id = app_reseller_id()));
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP POLICY IF EXISTS audit_logs_read ON audit_logs;
DROP POLICY IF EXISTS audit_logs_insert ON audit_logs;
ALTER TABLE audit_logs DISABLE ROW LEVEL SECURITY;
DROP POLICY IF EXISTS brands_write ON brands;
DROP POLICY IF EXISTS brands_read ON brands;
ALTER TABLE brands DISABLE ROW LEVEL SECURITY;
DROP POLICY IF EXISTS domains_write ON domains;
DROP POLICY IF EXISTS domains_read ON domains;
ALTER TABLE domains DISABLE ROW LEVEL SECURITY;
DROP POLICY IF EXISTS branches_isolation ON branches;
ALTER TABLE branches DISABLE ROW LEVEL SECURITY;
DROP POLICY IF EXISTS tenants_isolation ON tenants;
ALTER TABLE tenants DISABLE ROW LEVEL SECURITY;
DROP POLICY IF EXISTS resellers_isolation ON resellers;
ALTER TABLE resellers DISABLE ROW LEVEL SECURITY;
DROP FUNCTION IF EXISTS erp_resolve_domain(text);
DROP FUNCTION IF EXISTS app_reseller_id();
DROP FUNCTION IF EXISTS app_tenant_id();
DROP FUNCTION IF EXISTS app_is_platform();
SQL);
    }
};
