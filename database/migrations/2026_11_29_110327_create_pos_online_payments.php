<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 10B — pagamentos online no PDV.
 *
 * payment_terminals: maquininhas Mercado Pago Point da empresa, cada uma ligada a uma filial (o PDV da filial usa).
 * payment_charges.terminal_id: a maquininha que recebeu a cobrança (para cancelar a intenção nela).
 * pos_payments.charge_id: o Pix/cartão online já pago que quitou aquele pagamento da venda.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_terminals', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('branch_id')->constrained('branches')->cascadeOnDelete();
            $t->foreignUuid('account_id')->constrained('payment_accounts')->cascadeOnDelete();
            $t->string('device_id', 120);
            $t->string('name', 80);
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['account_id', 'device_id']);
        });
        Schema::table('payment_charges', function (Blueprint $t) {
            $t->uuid('terminal_id')->nullable();
        });
        Schema::table('pos_payments', function (Blueprint $t) {
            $t->uuid('charge_id')->nullable();
        });
        $rule = 'app_is_platform() OR tenant_id = app_tenant_id()
            OR (app_tenant_id() IS NULL AND tenant_id IN (SELECT id FROM tenants WHERE reseller_id = app_reseller_id()))';
        DB::unprepared("ALTER TABLE payment_terminals ENABLE ROW LEVEL SECURITY;
            CREATE POLICY payment_terminals_isolation ON payment_terminals USING ({$rule}) WITH CHECK ({$rule});");
    }

    public function down(): void
    {
        Schema::table('pos_payments', fn (Blueprint $t) => $t->dropColumn('charge_id'));
        Schema::table('payment_charges', fn (Blueprint $t) => $t->dropColumn('terminal_id'));
        Schema::dropIfExists('payment_terminals');
    }
};
