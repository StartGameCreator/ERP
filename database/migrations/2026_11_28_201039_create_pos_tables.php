<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * PDV (frente de caixa) — primeira versão, online e responsiva.
 *
 * A venda do PDV é um pedido de venda (canal "pos") criado, confirmado e faturado de uma vez, com os pagamentos
 * em pos_payments (várias formas por venda; troco só em dinheiro). Etiqueta de balança: parâmetros por empresa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $t) {
            $t->string('pos_scale_prefix', 1)->default('2');         // EAN-13 de balança começa com 2
            $t->unsignedTinyInteger('pos_scale_code_digits')->default(5); // dígitos do código do produto na etiqueta
            $t->string('pos_scale_mode', 6)->default('price');       // price (etiqueta traz o preço) | weight (traz o peso)
        });

        Schema::table('sales_orders', function (Blueprint $t) {
            $t->string('channel', 10)->default('backoffice'); // backoffice | pos
        });

        // "Consumidor final" das vendas sem identificação, por filial (a NFC-e é sempre presencial, na UF da loja).
        Schema::table('branches', function (Blueprint $t) {
            $t->foreignUuid('pos_customer_id')->nullable()->constrained('people')->nullOnDelete();
        });

        Schema::create('pos_payments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('sales_order_id')->constrained('sales_orders')->cascadeOnDelete();
            $t->foreignUuid('payment_method_id')->constrained('payment_methods')->restrictOnDelete();
            $t->string('method_type', 12);                  // cópia do tipo (cash, pix, credit_card…) no momento da venda
            $t->unsignedBigInteger('amount_cents');         // valor entregue nesta forma
            $t->unsignedBigInteger('change_cents')->default(0); // troco devolvido (só dinheiro)
            $t->foreignUuid('cash_session_id')->nullable()->constrained('cash_sessions')->nullOnDelete();
            $t->foreignUuid('title_id')->nullable()->constrained('titles')->nullOnDelete();
            $t->timestamps();
            $t->index(['tenant_id', 'cash_session_id']);
        });
        $rule = 'app_is_platform() OR tenant_id = app_tenant_id()
            OR (app_tenant_id() IS NULL AND tenant_id IN (SELECT id FROM tenants WHERE reseller_id = app_reseller_id()))';
        DB::unprepared("ALTER TABLE pos_payments ENABLE ROW LEVEL SECURITY;
            CREATE POLICY pos_payments_isolation ON pos_payments USING ({$rule}) WITH CHECK ({$rule});");
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_payments');
        Schema::table('branches', fn (Blueprint $t) => $t->dropConstrainedForeignId('pos_customer_id'));
        Schema::table('sales_orders', fn (Blueprint $t) => $t->dropColumn('channel'));
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn(['pos_scale_prefix', 'pos_scale_code_digits', 'pos_scale_mode']));
    }
};
