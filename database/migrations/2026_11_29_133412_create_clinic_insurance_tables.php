<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 13B — Clínicas: convênios.
 *
 * clinic_insurers: operadoras (registro ANS, CNPJ, pessoa do cadastro que recebe os títulos, prazo de pagamento).
 * clinic_insurance_plans: planos da operadora. clinic_insurer_prices: valor e código TUSS de cada procedimento.
 * clinic_patient_cards: carteirinhas do paciente (plano, número, validade).
 * agenda_appointments: atendimento por convênio (carteirinha, senha/autorização, valor do convênio); price_cents
 *   passa a ser o que o paciente paga (coparticipação; 0 se nada).
 * clinic_claims: guias (uma por atendimento por convênio), com situação e o que foi pago/glosado.
 * clinic_claim_batches: lotes por operadora, que viram título a receber da operadora no financeiro.
 */
return new class extends Migration
{
    private const TABLES = ['clinic_insurers', 'clinic_insurance_plans', 'clinic_insurer_prices', 'clinic_patient_cards', 'clinic_claim_batches', 'clinic_claims'];

    public function up(): void
    {
        Schema::create('clinic_insurers', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('person_id')->constrained('people')->restrictOnDelete();
            $t->string('name', 120);
            $t->string('ans_code', 6)->nullable();
            $t->unsignedSmallInteger('payment_days')->default(30);
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        Schema::create('clinic_insurance_plans', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('insurer_id')->constrained('clinic_insurers')->cascadeOnDelete();
            $t->string('name', 120);
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        Schema::create('clinic_insurer_prices', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('insurer_id')->constrained('clinic_insurers')->cascadeOnDelete();
            $t->foreignUuid('product_id')->constrained('products')->cascadeOnDelete();
            $t->unsignedBigInteger('price_cents');
            $t->unsignedBigInteger('copay_cents')->default(0);
            $t->string('tuss_code', 10)->nullable();
            $t->timestamps();
            $t->unique(['insurer_id', 'product_id']);
        });
        Schema::create('clinic_patient_cards', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('patient_id')->constrained('clinic_patients')->cascadeOnDelete();
            $t->foreignUuid('plan_id')->constrained('clinic_insurance_plans')->restrictOnDelete();
            $t->string('number', 30);
            $t->date('valid_until')->nullable();
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        Schema::table('agenda_appointments', function (Blueprint $t) {
            $t->foreignUuid('card_id')->nullable()->constrained('clinic_patient_cards')->nullOnDelete();
            $t->string('authorization', 30)->nullable();
            $t->unsignedBigInteger('insurer_price_cents')->nullable();
        });
        Schema::create('clinic_claim_batches', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('insurer_id')->constrained('clinic_insurers')->restrictOnDelete();
            $t->unsignedBigInteger('number');
            $t->string('status', 10)->default('sent');    // sent | settled
            $t->unsignedBigInteger('total_cents');
            $t->unsignedBigInteger('paid_cents')->default(0);
            $t->unsignedBigInteger('denied_cents')->default(0);
            $t->uuid('title_id')->nullable();
            $t->uuid('user_id')->nullable();
            $t->timestamp('sent_at');
            $t->timestamp('settled_at')->nullable();
            $t->timestamps();
            $t->unique(['tenant_id', 'number']);
        });
        Schema::create('clinic_claims', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('insurer_id')->constrained('clinic_insurers')->restrictOnDelete();
            $t->foreignUuid('appointment_id')->unique()->constrained('agenda_appointments')->restrictOnDelete();
            $t->foreignUuid('card_id')->constrained('clinic_patient_cards')->restrictOnDelete();
            $t->foreignUuid('batch_id')->nullable()->constrained('clinic_claim_batches')->nullOnDelete();
            $t->foreignUuid('product_id')->constrained('products')->restrictOnDelete();
            $t->string('tuss_code', 10)->nullable();
            $t->string('authorization', 30)->nullable();
            $t->date('service_date');
            $t->unsignedBigInteger('amount_cents');
            $t->unsignedBigInteger('paid_cents')->default(0);
            $t->string('status', 10)->default('pending'); // pending | batched | paid | denied | partial
            $t->string('denial_reason', 255)->nullable();
            $t->timestamps();
            $t->index(['insurer_id', 'status']);
        });

        $rule = 'app_is_platform() OR tenant_id = app_tenant_id()
            OR (app_tenant_id() IS NULL AND tenant_id IN (SELECT id FROM tenants WHERE reseller_id = app_reseller_id()))';
        foreach (self::TABLES as $table) {
            DB::unprepared("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY; CREATE POLICY {$table}_isolation ON {$table} USING ({$rule}) WITH CHECK ({$rule});");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_claims');
        Schema::dropIfExists('clinic_claim_batches');
        Schema::table('agenda_appointments', fn (Blueprint $t) => $t->dropConstrainedForeignId('card_id'));
        Schema::table('agenda_appointments', fn (Blueprint $t) => $t->dropColumn(['authorization', 'insurer_price_cents']));
        foreach (['clinic_patient_cards', 'clinic_insurer_prices', 'clinic_insurance_plans', 'clinic_insurers'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
