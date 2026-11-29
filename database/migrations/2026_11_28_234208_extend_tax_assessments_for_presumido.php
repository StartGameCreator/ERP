<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 9.6 (parte B): Lucro Presumido e apuração do ICMS.
 *
 * - tax_assessments ganha a filial (o ICMS é apurado por estabelecimento/IE) e a unicidade passa a ser por
 *   empresa + tipo + mês + filial.
 * - simples_monthly_inputs vira fiscal_monthly_inputs (serve a todos os regimes) com "outras receitas"
 *   (financeiras, aluguéis, ganhos — entram 100% na base do IRPJ/CSLL do Presumido).
 * - tenants.fiscal_presumption: percentuais de presunção do IRPJ/CSLL ajustados pela empresa (nulo = padrão legal).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tax_assessments', function (Blueprint $t) {
            $t->foreignUuid('branch_id')->nullable()->after('kind')->constrained('branches')->restrictOnDelete();
        });
        DB::statement('DROP INDEX IF EXISTS tax_assessments_one_closed');
        DB::statement("CREATE UNIQUE INDEX tax_assessments_one_closed ON tax_assessments (tenant_id, kind, period, (coalesce(branch_id::text, ''))) WHERE status = 'closed'");

        Schema::rename('simples_monthly_inputs', 'fiscal_monthly_inputs');
        Schema::table('fiscal_monthly_inputs', function (Blueprint $t) {
            $t->unsignedBigInteger('other_revenue_cents')->default(0)->after('payroll_cents');
        });

        Schema::table('tenants', function (Blueprint $t) {
            $t->jsonb('fiscal_presumption')->nullable(); // {goods_irpj, goods_csll, services_irpj, services_csll} em %
        });
    }

    public function down(): void
    {
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn('fiscal_presumption'));
        Schema::table('fiscal_monthly_inputs', fn (Blueprint $t) => $t->dropColumn('other_revenue_cents'));
        Schema::rename('fiscal_monthly_inputs', 'simples_monthly_inputs');
        DB::statement('DROP INDEX IF EXISTS tax_assessments_one_closed');
        DB::statement("CREATE UNIQUE INDEX tax_assessments_one_closed ON tax_assessments (tenant_id, kind, period) WHERE status = 'closed'");
        Schema::table('tax_assessments', fn (Blueprint $t) => $t->dropConstrainedForeignId('branch_id'));
    }
};
