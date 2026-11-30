<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 9.3 — cálculo dos tributos por item e por documento.
 *
 * Cada tributo de cada item vira uma linha em document_taxes (base, alíquota, valor, CST, regra), base das
 * apurações (9.6) e do SPED (9.7). O item guarda o CFOP e a memória de cálculo; o documento guarda os totais.
 * Ao faturar, o cálculo é congelado (taxes_frozen_at): mudar uma regra depois não altera o que foi faturado.
 */
return new class extends Migration
{
    private const RLS = 'app_is_platform() OR tenant_id = app_tenant_id()
        OR (app_tenant_id() IS NULL AND tenant_id IN (SELECT id FROM tenants WHERE reseller_id = app_reseller_id()))';

    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $t) {
            // Tema 69 do STF (RE 574.706) / Lei 14.592/2023: ICMS destacado fora da base de PIS/COFINS.
            $t->boolean('fiscal_exclude_icms_from_pis_cofins')->default(true);
        });

        // Alíquota de crédito de ICMS do Simples Nacional ao adquirente, informada mês a mês (LC 123/2006, art. 23).
        Schema::create('simples_credit_rates', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->date('period');                 // 1º dia do mês
            $t->decimal('rate', 7, 4);
            $t->uuid('user_id')->nullable();
            $t->timestamps();
            $t->unique(['tenant_id', 'period']);
        });

        Schema::table('sales_orders', function (Blueprint $t) {
            $t->foreignUuid('fiscal_operation_id')->nullable()->constrained('fiscal_operations')->nullOnDelete();
            $t->string('fiscal_status', 10)->default('none'); // none (sem módulo fiscal) | ok | error
            $t->jsonb('fiscal_messages')->nullable();         // erros e avisos do cálculo
            $t->jsonb('tax_totals')->nullable();               // totais por tributo (centavos)
            $t->unsignedBigInteger('taxes_added_cents')->default(0); // ST + FCP-ST + IPI somados ao total
            $t->timestamp('taxes_frozen_at')->nullable();
        });

        Schema::table('sales_order_items', function (Blueprint $t) {
            $t->string('cfop', 4)->nullable();
            $t->unsignedBigInteger('order_discount_cents')->default(0); // rateio do desconto do documento
            $t->unsignedBigInteger('taxes_added_cents')->default(0);
            $t->jsonb('tax_memory')->nullable();
        });

        Schema::create('document_taxes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->string('document_type', 20);   // sales_order
            $t->uuid('document_id');
            $t->uuid('item_id');
            // icms | icms_st | fcp | fcp_st | icms_sn_credit | difal | difal_fcp | ipi | pis | cofins | cbs | ibs_uf | ibs_mun
            $t->string('tax', 16);
            $t->string('code', 4)->nullable(); // CST/CSOSN
            $t->bigInteger('base_cents');
            $t->decimal('rate', 9, 4);
            $t->bigInteger('amount_cents');
            $t->jsonb('details')->nullable();  // redução, MVA, diferimento, método do DIFAL…
            $t->uuid('rule_id')->nullable();
            $t->timestamps();
            $t->index(['document_type', 'document_id']);
            $t->index(['tenant_id', 'tax']);
        });

        foreach (['simples_credit_rates', 'document_taxes'] as $table) {
            DB::unprepared("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY;
                CREATE POLICY {$table}_isolation ON {$table} USING (".self::RLS.') WITH CHECK ('.self::RLS.');');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('document_taxes');
        Schema::table('sales_order_items', fn (Blueprint $t) => $t->dropColumn(['cfop', 'order_discount_cents', 'taxes_added_cents', 'tax_memory']));
        Schema::table('sales_orders', function (Blueprint $t) {
            $t->dropConstrainedForeignId('fiscal_operation_id');
            $t->dropColumn(['fiscal_status', 'fiscal_messages', 'tax_totals', 'taxes_added_cents', 'taxes_frozen_at']);
        });
        Schema::dropIfExists('simples_credit_rates');
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn('fiscal_exclude_icms_from_pis_cofins'));
    }
};
