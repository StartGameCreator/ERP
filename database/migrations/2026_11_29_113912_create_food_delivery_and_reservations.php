<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 11B — Food: delivery, balcão (para levar) e reservas.
 *
 * food_tabs ganha o tipo (mesa, balcão, delivery, retirada), o cliente (nome, telefone, endereço), a taxa de entrega,
 * o entregador e a situação da entrega (recebido → em preparo → saiu para entrega → entregue).
 * sales_orders.delivery_fee_cents: taxa de entrega cobrada junto, fora da nota (como a taxa de serviço).
 * tenants.food_delivery_fee_cents: taxa de entrega padrão.
 * food_reservations: reservas por filial (data/hora, pessoas, mesa opcional, situação).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('food_tabs', function (Blueprint $t) {
            $t->string('kind', 10)->default('table');           // table | counter | delivery | takeout
            $t->string('customer_name', 120)->nullable();
            $t->string('customer_phone', 20)->nullable();
            $t->jsonb('address')->nullable();                   // {street, number, complement, district, city, reference}
            $t->unsignedBigInteger('delivery_fee_cents')->default(0);
            $t->string('delivery_status', 12)->nullable();      // received | preparing | dispatched | delivered
            $t->string('driver', 80)->nullable();
            $t->timestamp('dispatched_at')->nullable();
            $t->timestamp('delivered_at')->nullable();
        });
        Schema::table('sales_orders', fn (Blueprint $t) => $t->unsignedBigInteger('delivery_fee_cents')->default(0));
        Schema::table('tenants', fn (Blueprint $t) => $t->unsignedBigInteger('food_delivery_fee_cents')->default(0));
        Schema::create('food_reservations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('branch_id')->constrained('branches')->cascadeOnDelete();
            $t->foreignUuid('table_id')->nullable()->constrained('food_tables')->nullOnDelete();
            $t->string('name', 120);
            $t->string('phone', 20)->nullable();
            $t->unsignedSmallInteger('people')->default(2);
            $t->timestamp('reserved_for');
            $t->string('status', 10)->default('booked');        // booked | seated | canceled | no_show
            $t->string('notes', 255)->nullable();
            $t->uuid('tab_id')->nullable();
            $t->uuid('user_id')->nullable();
            $t->timestamps();
            $t->index(['branch_id', 'reserved_for']);
        });
        $rule = 'app_is_platform() OR tenant_id = app_tenant_id()
            OR (app_tenant_id() IS NULL AND tenant_id IN (SELECT id FROM tenants WHERE reseller_id = app_reseller_id()))';
        DB::unprepared("ALTER TABLE food_reservations ENABLE ROW LEVEL SECURITY; CREATE POLICY food_reservations_isolation ON food_reservations USING ({$rule}) WITH CHECK ({$rule});");
    }

    public function down(): void
    {
        Schema::dropIfExists('food_reservations');
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn('food_delivery_fee_cents'));
        Schema::table('sales_orders', fn (Blueprint $t) => $t->dropColumn('delivery_fee_cents'));
        Schema::table('food_tabs', fn (Blueprint $t) => $t->dropColumn(['kind', 'customer_name', 'customer_phone', 'address', 'delivery_fee_cents', 'delivery_status', 'driver', 'dispatched_at', 'delivered_at']));
    }
};
