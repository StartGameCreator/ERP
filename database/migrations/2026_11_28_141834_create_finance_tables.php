<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 8 — Financeiro: plano de contas, contas financeiras, títulos a receber/pagar, baixas,
 * lançamentos (o saldo de cada conta é a soma deles), caixa por filial e conciliação OFX.
 * Valores em centavos.
 */
return new class extends Migration
{
    private const TENANT_TABLES = [
        'financial_categories', 'financial_accounts', 'cash_sessions', 'titles', 'financial_entries', 'settlements', 'statement_imports', 'statement_lines',
    ];

    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $t) {
            // Encargos por atraso nos títulos a receber, em pontos-base (100 = 1%).
            $t->unsignedInteger('fin_interest_monthly_bp')->default(100);
            $t->unsignedInteger('fin_fine_bp')->default(200);
        });

        Schema::create('financial_categories', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->uuid('parent_id')->nullable();
            $t->string('type', 10); // income | expense
            $t->string('name', 80);
            $t->string('system_key', 30)->nullable(); // categorias usadas pela geração automática (sales, purchases…)
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->index(['tenant_id', 'type']);
            $t->unique(['tenant_id', 'system_key']);
        });
        Schema::table('financial_categories', fn (Blueprint $t) => $t->foreign('parent_id')->references('id')->on('financial_categories')->nullOnDelete());

        Schema::create('financial_accounts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $t->string('type', 10); // bank | cash | wallet
            $t->string('name', 80);
            $t->string('bank_code', 5)->nullable();
            $t->string('agency', 10)->nullable();
            $t->string('number', 20)->nullable();
            $t->bigInteger('opening_balance_cents')->default(0);
            $t->date('opening_date');
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['tenant_id', 'name']);
        });

        Schema::create('cash_sessions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('account_id')->constrained('financial_accounts')->restrictOnDelete();
            $t->string('status', 10)->default('open'); // open | closed
            $t->bigInteger('opening_balance_cents');
            $t->uuid('opened_by')->nullable();
            $t->timestamp('opened_at');
            $t->bigInteger('expected_cents')->nullable();
            $t->bigInteger('counted_cents')->nullable();
            $t->bigInteger('difference_cents')->nullable();
            $t->uuid('closed_by')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->string('notes', 255)->nullable();
            $t->timestamps();
        });
        DB::statement("CREATE UNIQUE INDEX cash_sessions_one_open ON cash_sessions (account_id) WHERE status = 'open'");

        Schema::create('titles', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $t->string('kind', 12); // receivable | payable
            $t->unsignedBigInteger('number');
            $t->foreignUuid('person_id')->nullable()->constrained('people')->restrictOnDelete();
            $t->foreignUuid('category_id')->nullable()->constrained('financial_categories')->nullOnDelete();
            $t->string('description', 200);
            $t->string('document_type', 30)->nullable(); // sales_order | purchase_order | return_document
            $t->uuid('document_id')->nullable();
            $t->unsignedSmallInteger('installment')->default(1);
            $t->unsignedSmallInteger('installments')->default(1);
            $t->date('issue_date');
            $t->date('due_date');
            $t->unsignedBigInteger('amount_cents');
            $t->unsignedBigInteger('paid_cents')->default(0);     // principal já quitado
            $t->unsignedBigInteger('deducted_cents')->default(0); // abatimentos (devoluções)
            $t->unsignedBigInteger('interest_cents')->default(0);
            $t->unsignedBigInteger('fine_cents')->default(0);
            $t->unsignedBigInteger('discount_cents')->default(0);
            $t->string('status', 10)->default('open'); // open | partial | paid | canceled
            $t->string('notes', 500)->nullable();
            $t->timestamp('canceled_at')->nullable();
            $t->timestamps();
            $t->unique(['tenant_id', 'kind', 'number']);
            $t->index(['tenant_id', 'kind', 'status', 'due_date']);
            $t->index(['document_type', 'document_id']);
        });

        Schema::create('financial_entries', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('account_id')->constrained('financial_accounts')->restrictOnDelete();
            $t->string('direction', 3); // in | out
            $t->unsignedBigInteger('amount_cents');
            $t->date('entry_date');
            $t->foreignUuid('category_id')->nullable()->constrained('financial_categories')->nullOnDelete();
            $t->foreignUuid('title_id')->nullable()->constrained('titles')->restrictOnDelete();
            $t->foreignUuid('cash_session_id')->nullable()->constrained('cash_sessions')->nullOnDelete();
            $t->uuid('transfer_id')->nullable();
            $t->uuid('reverses_entry_id')->nullable(); // estorno de outro lançamento
            $t->string('origin', 20); // settlement | reversal | transfer | manual | cash_difference | statement
            $t->string('description', 200);
            $t->timestamp('reconciled_at')->nullable();
            $t->uuid('user_id')->nullable();
            $t->timestamps();
            $t->bigInteger('seq')->generatedAs()->always();
            $t->index(['tenant_id', 'account_id', 'entry_date']);
        });
        // Lançamento não se apaga: corrige-se com estorno.
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION financial_entries_no_delete() RETURNS trigger AS $$
BEGIN
    RAISE EXCEPTION 'financial_entries não pode ser apagado: registre um estorno';
END;
$$ LANGUAGE plpgsql;
CREATE TRIGGER financial_entries_no_delete BEFORE DELETE ON financial_entries FOR EACH ROW EXECUTE FUNCTION financial_entries_no_delete();
SQL);

        Schema::create('settlements', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('title_id')->constrained('titles')->restrictOnDelete();
            $t->foreignUuid('entry_id')->constrained('financial_entries')->restrictOnDelete();
            $t->foreignUuid('payment_method_id')->nullable()->constrained('payment_methods')->nullOnDelete();
            $t->date('paid_at');
            $t->unsignedBigInteger('principal_cents');
            $t->unsignedBigInteger('interest_cents')->default(0);
            $t->unsignedBigInteger('fine_cents')->default(0);
            $t->unsignedBigInteger('discount_cents')->default(0);
            $t->unsignedBigInteger('total_cents'); // principal + juros + multa − desconto (o que moveu a conta)
            $t->timestamp('reversed_at')->nullable();
            $t->uuid('user_id')->nullable();
            $t->timestamps();
        });

        Schema::create('statement_imports', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('account_id')->constrained('financial_accounts')->restrictOnDelete();
            $t->string('file_name', 200);
            $t->date('period_start')->nullable();
            $t->date('period_end')->nullable();
            $t->unsignedInteger('lines_count')->default(0);
            $t->uuid('user_id')->nullable();
            $t->timestamps();
        });

        Schema::create('statement_lines', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('statement_import_id')->constrained('statement_imports')->cascadeOnDelete();
            $t->foreignUuid('account_id')->constrained('financial_accounts')->restrictOnDelete();
            $t->string('fitid', 100);
            $t->date('posted_at');
            $t->bigInteger('amount_cents'); // positivo = crédito; negativo = débito
            $t->string('memo', 255)->nullable();
            $t->string('status', 10)->default('unmatched'); // unmatched | matched | ignored
            $t->foreignUuid('entry_id')->nullable()->constrained('financial_entries')->nullOnDelete();
            $t->timestamps();
            $t->unique(['account_id', 'fitid']); // reimportar o mesmo extrato não duplica
        });

        foreach (self::TENANT_TABLES as $table) {
            $rule = 'app_is_platform() OR tenant_id = app_tenant_id()
                OR (app_tenant_id() IS NULL AND tenant_id IN (SELECT id FROM tenants WHERE reseller_id = app_reseller_id()))';
            DB::unprepared("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY;
                CREATE POLICY {$table}_isolation ON {$table} USING ({$rule}) WITH CHECK ({$rule});");
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::TENANT_TABLES) as $table) {
            Schema::dropIfExists($table);
        }
        DB::unprepared('DROP FUNCTION IF EXISTS financial_entries_no_delete() CASCADE');
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn(['fin_interest_monthly_bp', 'fin_fine_bp']));
    }
};
