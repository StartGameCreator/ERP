<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sitemap (ADR 0031): endereços públicos de agendamento online do domínio, sem login.
 * Domínio de revendedor → as filiais com agendamento ligado das empresas dele; domínio da plataforma → as das empresas
 * cujo revendedor não tem domínio verificado. Devolve só o endereço (slug).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION erp_public_booking_slugs(p_reseller uuid) RETURNS SETOF text
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS
$$
    SELECT b.agenda_booking_slug
      FROM branches b
      JOIN tenants t ON t.id = b.tenant_id
     WHERE b.agenda_booking_slug IS NOT NULL
       AND t.status = 'active' AND t.deleted_at IS NULL AND t.modules ? 'agenda'
       AND CASE WHEN p_reseller IS NOT NULL THEN t.reseller_id = p_reseller
                ELSE NOT EXISTS (SELECT 1 FROM domains d WHERE d.reseller_id = t.reseller_id AND d.verified_at IS NOT NULL) END
     ORDER BY 1
     LIMIT 5000
$$;
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP FUNCTION IF EXISTS erp_public_booking_slugs(uuid);');
    }
};
