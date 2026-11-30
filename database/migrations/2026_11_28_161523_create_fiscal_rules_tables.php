<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 9.2 — motor de regras tributárias.
 *
 * Naturezas de operação e regras fiscais existem em dois níveis: da PLATAFORMA (tenant_id nulo, regras-base
 * por UF, valem para todas as empresas) e da EMPRESA (exceções próprias, vencem as da plataforma).
 * Cada regra trata de UM tributo (CFOP, ICMS, ICMS-ST, IPI, PIS/COFINS ou CBS/IBS): condições → resultado,
 * com vigência e fonte legal. Entre as aplicáveis vence a mais específica; empate é erro de configuração.
 */
return new class extends Migration
{
    private const SCOPED = 'tenant_id IS NULL OR app_is_platform() OR tenant_id = app_tenant_id()
        OR (app_tenant_id() IS NULL AND tenant_id IN (SELECT id FROM tenants WHERE reseller_id = app_reseller_id()))';

    // Regras da plataforma (tenant_id nulo) só são gravadas pela plataforma.
    private const WRITE = 'app_is_platform() OR (tenant_id IS NOT NULL AND tenant_id = app_tenant_id())';

    public function up(): void
    {
        Schema::create('fiscal_operations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->nullable()->constrained('tenants')->cascadeOnDelete();
            $t->string('kind', 30);  // sale | sale_return | purchase_return | transfer | bonus | repair_shipment | demo_shipment | industrialization_shipment
            $t->string('name', 120);
            $t->string('direction', 3);          // out | in (tipo da NF-e: 1 saída, 0 entrada)
            $t->unsignedTinyInteger('purpose');  // finNFe: 1 normal, 4 devolução
            $t->boolean('is_revenue');           // gera receita (PIS/COFINS, apurações)
            $t->jsonb('cfops');                  // natureza do item → {state, interstate}
            $t->boolean('active')->default(true);
            $t->string('notes', 500)->nullable();
            $t->timestamps();
        });
        DB::statement('CREATE UNIQUE INDEX fiscal_operations_platform_kind ON fiscal_operations (kind) WHERE tenant_id IS NULL');
        DB::statement('CREATE UNIQUE INDEX fiscal_operations_tenant_name ON fiscal_operations (tenant_id, lower(name)) WHERE tenant_id IS NOT NULL');

        Schema::create('fiscal_rules', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->nullable()->constrained('tenants')->cascadeOnDelete();
            $t->string('tax', 12);               // cfop | icms | icms_st | ipi | pis_cofins | ibs_cbs
            $t->string('name', 150);
            // ---- Condições (nulo = qualquer) ----
            $t->string('operation_kind', 30)->nullable();
            $t->foreignUuid('operation_id')->nullable()->constrained('fiscal_operations')->cascadeOnDelete();
            $t->string('issuer_regime', 10)->nullable();   // mei | simples | presumido | real
            $t->string('uf_origin', 2)->nullable();
            $t->string('uf_destination', 2)->nullable();
            $t->string('scope', 12)->nullable();           // state | interstate
            $t->string('recipient_type', 16)->nullable();  // contributor | exempt | non_contributor
            $t->boolean('final_consumer')->nullable();
            $t->string('ncm_prefix', 8)->nullable();
            $t->string('cest', 7)->nullable();
            $t->unsignedTinyInteger('product_origin')->nullable();
            $t->string('item_nature', 12)->nullable();     // resale | production
            $t->foreignUuid('product_id')->nullable()->constrained('products')->cascadeOnDelete();
            // ---- Resultado (formato por tributo, validado pela aplicação) ----
            $t->jsonb('result');
            $t->date('valid_from');
            $t->date('valid_until')->nullable();
            $t->string('legal_act', 300)->nullable();
            $t->boolean('validated')->default(false); // conferida por contador
            $t->boolean('active')->default(true);
            $t->string('notes', 500)->nullable();
            $t->uuid('user_id')->nullable();
            $t->string('seed_key', 80)->nullable()->unique(); // regras-base semeadas (não são sobrescritas ao semear de novo)
            $t->timestamps();
            $t->index(['tax', 'operation_kind', 'valid_from']);
            $t->index(['tenant_id', 'tax']);
        });

        foreach (['fiscal_operations', 'fiscal_rules'] as $table) {
            DB::unprepared("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY;
                CREATE POLICY {$table}_read ON {$table} FOR SELECT USING (".self::SCOPED.");
                CREATE POLICY {$table}_insert ON {$table} FOR INSERT WITH CHECK (".self::WRITE.');
                CREATE POLICY '.$table.'_update ON '.$table.' FOR UPDATE USING ('.self::WRITE.') WITH CHECK ('.self::WRITE.');
                CREATE POLICY '.$table.'_delete ON '.$table.' FOR DELETE USING ('.self::WRITE.');');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fiscal_rules');
        Schema::dropIfExists('fiscal_operations');
    }
};
