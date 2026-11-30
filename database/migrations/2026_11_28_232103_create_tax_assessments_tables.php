<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 9.6 (parte A) — apurações do Simples Nacional e do MEI.
 *
 * tax_assessments: uma apuração por empresa, tipo e mês. Aberta = prévia recalculada a cada consulta; fechada = resultado
 *   gravado (memória de cálculo), título a pagar gerado e período travado para novos faturamentos/entradas.
 * simples_monthly_inputs: receita bruta de meses anteriores ao uso do sistema (base do RBT12) e folha de salários
 *   (fator "r"), informadas pela empresa/contador.
 * fiscal_parameters: parâmetros da plataforma com vigência (ex.: salário mínimo, base do DAS-MEI).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_assessments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->string('kind', 12);                    // simples | mei (depois: icms, pis_cofins, irpj_csll…)
            $t->date('period');                        // 1º dia do mês
            $t->string('status', 8)->default('closed'); // closed | reopened (prévias não são gravadas)
            $t->jsonb('result');                       // memória de cálculo completa
            $t->unsignedBigInteger('amount_cents');    // valor a pagar
            $t->date('due_date');
            $t->foreignUuid('title_id')->nullable()->constrained('titles')->nullOnDelete();
            $t->uuid('closed_by')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->uuid('reopened_by')->nullable();
            $t->timestamp('reopened_at')->nullable();
            $t->string('reopen_reason', 255)->nullable();
            $t->timestamps();
            $t->index(['tenant_id', 'kind', 'period']);
        });
        // Uma apuração fechada por empresa, tipo e mês.
        DB::statement("CREATE UNIQUE INDEX tax_assessments_one_closed ON tax_assessments (tenant_id, kind, period) WHERE status = 'closed'");

        Schema::create('simples_monthly_inputs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->date('period');
            $t->unsignedBigInteger('external_revenue_cents')->default(0); // receita bruta fora do sistema
            $t->unsignedBigInteger('payroll_cents')->default(0);          // folha de salários com encargos (fator "r")
            $t->uuid('user_id')->nullable();
            $t->timestamps();
            $t->unique(['tenant_id', 'period']);
        });

        Schema::create('fiscal_parameters', function (Blueprint $t) {
            $t->id();
            $t->string('key', 40);                      // minimum_wage
            $t->date('valid_from');
            $t->bigInteger('value');                    // em centavos (ou unidade indicada pela chave)
            $t->string('legal_act', 200)->nullable();
            $t->timestamps();
            $t->unique(['key', 'valid_from']);
        });
        // Salário mínimo de 2025 (Decreto 12.342/2024). Anos seguintes: cadastrados pela plataforma quando publicados.
        DB::table('fiscal_parameters')->insert(['key' => 'minimum_wage', 'valid_from' => '2025-01-01', 'value' => 151800,
            'legal_act' => 'Decreto 12.342/2024', 'created_at' => now(), 'updated_at' => now()]);

        foreach (['tax_assessments', 'simples_monthly_inputs'] as $table) {
            $rule = 'app_is_platform() OR tenant_id = app_tenant_id()
                OR (app_tenant_id() IS NULL AND tenant_id IN (SELECT id FROM tenants WHERE reseller_id = app_reseller_id()))';
            DB::unprepared("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY;
                CREATE POLICY {$table}_isolation ON {$table} USING ({$rule}) WITH CHECK ({$rule});");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fiscal_parameters');
        Schema::dropIfExists('simples_monthly_inputs');
        Schema::dropIfExists('tax_assessments');
    }
};
