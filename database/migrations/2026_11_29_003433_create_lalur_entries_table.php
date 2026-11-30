<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 9.6 (parte C): Lucro Real — lançamentos do LALUR (IRPJ) e do LACS (CSLL), parte A.
 *
 * Enquanto não há contabilidade completa no sistema, o contador informa por período (trimestre, ou mês na
 * estimativa por balancete) o lucro contábil antes do IR/CSLL e as adições e exclusões. A parte B (prejuízo fiscal e
 * base negativa a compensar) é controlada pelas apurações fechadas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lalur_entries', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->date('period');                       // 1º dia do período (mês ou trimestre)
            $t->string('kind', 20);                   // accounting_profit | addition | exclusion | part_b_opening
            $t->string('applies_to', 6);              // irpj | csll | both
            $t->string('description', 200);
            $t->bigInteger('amount_cents');           // lucro pode ser negativo (prejuízo contábil); adições/exclusões > 0
            $t->string('legal_basis', 200)->nullable(); // dispositivo legal da adição/exclusão
            $t->uuid('user_id')->nullable();
            $t->timestamps();
            $t->index(['tenant_id', 'period']);
        });
        $rule = 'app_is_platform() OR tenant_id = app_tenant_id()
            OR (app_tenant_id() IS NULL AND tenant_id IN (SELECT id FROM tenants WHERE reseller_id = app_reseller_id()))';
        DB::unprepared("ALTER TABLE lalur_entries ENABLE ROW LEVEL SECURITY;
            CREATE POLICY lalur_entries_isolation ON lalur_entries USING ({$rule}) WITH CHECK ({$rule});");
    }

    public function down(): void
    {
        Schema::dropIfExists('lalur_entries');
    }
};
