<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 9.7 — arquivos SPED (EFD ICMS/IPI por estabelecimento e EFD-Contribuições pela empresa).
 *
 * sped_files: cada arquivo gerado (texto já no formato do PVA), com o relatório das checagens internas.
 * tenants.fiscal_sped: dados do contador (registro 0100, obrigatório nos dois arquivos), códigos por UF (receita,
 *   ajuste do CIAP) que a empresa confere com a SEFAZ e a conta contábil do estoque (H010.COD_CTA).
 * fiscal_emitters.efd_profile / efd_activity: perfil da EFD ICMS/IPI (A, B ou C, definido pela SEFAZ) e
 *   indicador de atividade (0 industrial ou equiparado, 1 outros).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sped_files', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->string('kind', 14);                         // icms_ipi | contribuicoes
            $t->foreignUuid('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $t->date('period');
            $t->longText('content');                        // texto do arquivo (UTF-8 aqui; baixado em ISO-8859-1)
            $t->string('hash', 64);
            $t->unsignedInteger('lines');
            $t->jsonb('report');                            // erros e avisos das checagens internas
            $t->uuid('user_id')->nullable();
            $t->timestamps();
            $t->index(['tenant_id', 'kind', 'period']);
        });
        $rule = 'app_is_platform() OR tenant_id = app_tenant_id()
            OR (app_tenant_id() IS NULL AND tenant_id IN (SELECT id FROM tenants WHERE reseller_id = app_reseller_id()))';
        DB::unprepared("ALTER TABLE sped_files ENABLE ROW LEVEL SECURITY;
            CREATE POLICY sped_files_isolation ON sped_files USING ({$rule}) WITH CHECK ({$rule});");

        Schema::table('tenants', function (Blueprint $t) {
            $t->jsonb('fiscal_sped')->nullable(); // {accountant: {...}, codes: {UF: {...}}, inventory_account}
        });
        Schema::table('fiscal_emitters', function (Blueprint $t) {
            $t->char('efd_profile', 1)->default('A');
            $t->unsignedTinyInteger('efd_activity')->default(1);
        });
    }

    public function down(): void
    {
        Schema::table('fiscal_emitters', fn (Blueprint $t) => $t->dropColumn(['efd_profile', 'efd_activity']));
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn('fiscal_sped'));
        Schema::dropIfExists('sped_files');
    }
};
