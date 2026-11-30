<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Marketing e rastreamento (ADR 0031): IDs de ferramentas (Google Analytics 4, Tag Manager, Google Ads, Meta Pixel,
 * TikTok, Microsoft Clarity e UET, LinkedIn, Pinterest) e verificações de propriedade (Search Console, Bing, Meta,
 * Pinterest), por nível:
 *   plataforma (reseller_id e tenant_id vazios) → domínio da plataforma;
 *   revendedor (reseller_id)                    → domínio da marca do revendedor;
 *   empresa (tenant_id)                         → página de agendamento online da empresa.
 * Só IDs validados (nunca script livre). As páginas públicas leem por erp_public_marketing (SECURITY DEFINER), que
 * devolve apenas o necessário do nível pedido.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_settings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('reseller_id')->nullable()->constrained('resellers')->cascadeOnDelete();
            $t->foreignUuid('tenant_id')->nullable()->constrained('tenants')->cascadeOnDelete();
            $t->jsonb('tags')->default('{}');
            $t->jsonb('verifications')->default('{}');
            $t->jsonb('consent')->default('{}');      // {policy_url}
            $t->uuid('updated_by')->nullable();
            $t->timestamps();
        });
        DB::unprepared(<<<'SQL'
CREATE UNIQUE INDEX marketing_settings_owner ON marketing_settings (coalesce(reseller_id, '00000000-0000-0000-0000-000000000000'), coalesce(tenant_id, '00000000-0000-0000-0000-000000000000'));
ALTER TABLE marketing_settings ENABLE ROW LEVEL SECURITY;
CREATE POLICY marketing_settings_isolation ON marketing_settings
    USING (app_is_platform()
        OR (tenant_id IS NOT NULL AND tenant_id = app_tenant_id())
        OR (tenant_id IS NULL AND reseller_id IS NOT NULL AND reseller_id = app_reseller_id() AND app_tenant_id() IS NULL))
    WITH CHECK (app_is_platform()
        OR (tenant_id IS NOT NULL AND tenant_id = app_tenant_id())
        OR (tenant_id IS NULL AND reseller_id IS NOT NULL AND reseller_id = app_reseller_id() AND app_tenant_id() IS NULL));

-- Leitura pública (páginas sem login): só o nível pedido; empresa só se ativa e com o agendamento online ligado.
CREATE OR REPLACE FUNCTION erp_public_marketing(p_reseller uuid, p_tenant uuid) RETURNS TABLE (tags jsonb, verifications jsonb, consent jsonb)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS
$$
    SELECT m.tags, m.verifications, m.consent
      FROM marketing_settings m
     WHERE (p_tenant IS NOT NULL AND m.tenant_id = p_tenant
            AND EXISTS (SELECT 1 FROM tenants t WHERE t.id = p_tenant AND t.status = 'active' AND t.deleted_at IS NULL))
        OR (p_tenant IS NULL AND p_reseller IS NOT NULL AND m.tenant_id IS NULL AND m.reseller_id = p_reseller)
        OR (p_tenant IS NULL AND p_reseller IS NULL AND m.tenant_id IS NULL AND m.reseller_id IS NULL)
     LIMIT 1
$$;
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP FUNCTION IF EXISTS erp_public_marketing(uuid, uuid);');
        Schema::dropIfExists('marketing_settings');
    }
};
