<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 5 — planos, assinaturas e faturas em dois níveis:
 * plataforma → revendedor (plans.reseller_id NULL) e revendedor → empresa (plans.reseller_id = vendedor).
 * Em subscriptions/invoices: tenant_id preenchido = cliente é a empresa (vendedor = reseller_id);
 * tenant_id NULL = cliente é o revendedor reseller_id (vendedor = plataforma).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('reseller_id')->nullable()->constrained('resellers')->cascadeOnDelete();
            $t->string('name', 100);
            $t->string('description', 255)->nullable();
            $t->string('status', 20)->default('active'); // active | archived
            $t->unsignedSmallInteger('trial_days')->default(0);
            $t->jsonb('limits')->nullable();   // empresa: max_users, max_branches · revendedor: max_tenants
            $t->jsonb('modules')->nullable();  // códigos de config('erp.modules')
            $t->timestamps();

            $t->index(['reseller_id', 'status']);
        });

        Schema::create('plan_prices', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('plan_id')->constrained('plans')->cascadeOnDelete();
            $t->string('cycle', 20); // monthly | quarterly | yearly
            $t->unsignedInteger('amount_cents');
            $t->timestamps();

            $t->unique(['plan_id', 'cycle']);
        });

        Schema::create('subscriptions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('reseller_id')->constrained('resellers')->restrictOnDelete();
            $t->foreignUuid('tenant_id')->nullable()->constrained('tenants')->restrictOnDelete();
            $t->foreignUuid('plan_id')->constrained('plans')->restrictOnDelete();
            $t->string('cycle', 20);
            $t->unsignedInteger('amount_cents');
            $t->string('status', 20); // trialing | active | past_due | suspended | canceled
            $t->timestamp('trial_ends_at')->nullable();
            $t->timestamp('current_period_start')->nullable();
            $t->timestamp('current_period_end')->nullable();
            $t->timestamp('canceled_at')->nullable();
            $t->timestamps();

            $t->index(['reseller_id', 'status']);
            $t->index('tenant_id');
        });
        // Uma assinatura vigente por cliente (empresa ou revendedor).
        DB::statement("CREATE UNIQUE INDEX subscriptions_one_open_per_tenant ON subscriptions (tenant_id) WHERE tenant_id IS NOT NULL AND status <> 'canceled'");
        DB::statement("CREATE UNIQUE INDEX subscriptions_one_open_per_reseller ON subscriptions (reseller_id) WHERE tenant_id IS NULL AND status <> 'canceled'");

        DB::statement('CREATE SEQUENCE IF NOT EXISTS invoice_number_seq START 1000');
        Schema::create('invoices', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('number', 20)->unique();
            $t->foreignUuid('subscription_id')->constrained('subscriptions')->restrictOnDelete();
            $t->foreignUuid('reseller_id')->constrained('resellers')->restrictOnDelete();
            $t->foreignUuid('tenant_id')->nullable()->constrained('tenants')->restrictOnDelete();
            $t->unsignedInteger('amount_cents');
            $t->string('currency', 3)->default('BRL');
            $t->string('status', 20)->default('open'); // open | paid | void
            $t->timestamp('period_start');
            $t->timestamp('period_end');
            $t->timestamp('due_at');
            $t->timestamp('paid_at')->nullable();
            $t->string('payment_method', 30)->nullable();
            $t->string('notes', 255)->nullable();
            $t->uuid('paid_by')->nullable();
            $t->timestamps();

            $t->index(['reseller_id', 'status', 'due_at']);
            $t->index(['tenant_id', 'status']);
            $t->unique(['subscription_id', 'period_start']);
        });
        // A sequência pertence à coluna: é removida junto com a tabela.
        DB::statement('ALTER SEQUENCE invoice_number_seq OWNED BY invoices.number');

        // Módulos liberados (cópia do plano) e motivo da suspensão: a cobrança só reativa o que ela suspendeu.
        foreach (['resellers', 'tenants'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->jsonb('modules')->nullable();
                $t->string('suspended_reason', 20)->nullable(); // billing | manual
            });
        }

        DB::unprepared(<<<'SQL'
ALTER TABLE plans ENABLE ROW LEVEL SECURITY;
-- Leitura: o revendedor vê os planos da plataforma e os próprios; a empresa vê os do seu revendedor.
CREATE POLICY plans_read ON plans FOR SELECT
    USING (app_is_platform() OR reseller_id = app_reseller_id()
           OR (reseller_id IS NULL AND app_tenant_id() IS NULL AND app_reseller_id() IS NOT NULL));
CREATE POLICY plans_write ON plans FOR ALL
    USING (app_is_platform() OR (reseller_id = app_reseller_id() AND app_tenant_id() IS NULL))
    WITH CHECK (app_is_platform() OR (reseller_id = app_reseller_id() AND app_tenant_id() IS NULL));

ALTER TABLE plan_prices ENABLE ROW LEVEL SECURITY;
CREATE POLICY plan_prices_read ON plan_prices FOR SELECT USING (plan_id IN (SELECT id FROM plans));
CREATE POLICY plan_prices_write ON plan_prices FOR ALL
    USING (app_is_platform() OR plan_id IN (SELECT id FROM plans WHERE reseller_id = app_reseller_id() AND app_tenant_id() IS NULL))
    WITH CHECK (app_is_platform() OR plan_id IN (SELECT id FROM plans WHERE reseller_id = app_reseller_id() AND app_tenant_id() IS NULL));

-- Assinaturas e faturas: o cliente lê as suas; o revendedor lê as próprias e as das suas empresas,
-- mas só ALTERA as das suas empresas (nunca a própria assinatura nem as próprias faturas).
ALTER TABLE subscriptions ENABLE ROW LEVEL SECURITY;
CREATE POLICY subscriptions_read ON subscriptions FOR SELECT
    USING (app_is_platform() OR tenant_id = app_tenant_id() OR (app_tenant_id() IS NULL AND reseller_id = app_reseller_id()));
CREATE POLICY subscriptions_write ON subscriptions FOR ALL
    USING (app_is_platform() OR (app_tenant_id() IS NULL AND reseller_id = app_reseller_id() AND tenant_id IS NOT NULL))
    WITH CHECK (app_is_platform() OR (app_tenant_id() IS NULL AND reseller_id = app_reseller_id() AND tenant_id IS NOT NULL));

ALTER TABLE invoices ENABLE ROW LEVEL SECURITY;
CREATE POLICY invoices_read ON invoices FOR SELECT
    USING (app_is_platform() OR tenant_id = app_tenant_id() OR (app_tenant_id() IS NULL AND reseller_id = app_reseller_id()));
CREATE POLICY invoices_write ON invoices FOR ALL
    USING (app_is_platform() OR (app_tenant_id() IS NULL AND reseller_id = app_reseller_id() AND tenant_id IS NOT NULL))
    WITH CHECK (app_is_platform() OR (app_tenant_id() IS NULL AND reseller_id = app_reseller_id() AND tenant_id IS NOT NULL));
SQL);
    }

    public function down(): void
    {
        foreach (['resellers', 'tenants'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn(['modules', 'suspended_reason']));
        }
        Schema::dropIfExists('invoices');
        DB::statement('DROP SEQUENCE IF EXISTS invoice_number_seq');
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('plan_prices');
        Schema::dropIfExists('plans');
    }
};
