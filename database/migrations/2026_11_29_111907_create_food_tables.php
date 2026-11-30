<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 11A — Food (restaurantes): cardápio com adicionais, mesas, comandas, produção (cozinha/bar) e fechamento.
 *
 * products.kitchen_station: onde o item é preparado (cozinha, bar, …); vazio = cozinha.
 * product_modifier_groups / product_modifiers: grupos de adicionais/opções do produto (ex.: "Ponto da carne",
 *   mínimo 1, máximo 1; "Adicionais", 0 a 5), cada opção com acréscimo de preço.
 * food_tables: mesas da filial. food_tabs: comandas (com ou sem mesa), pessoas e taxa de serviço.
 * food_tab_items: itens lançados, com as opções escolhidas, observação, estação e situação na produção.
 * sales_orders.service_fee_cents: taxa de serviço (gorjeta, Lei 13.419/2017) cobrada junto, fora da nota fiscal.
 * tenants.food_service_fee_pct: taxa de serviço padrão da empresa (%).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', fn (Blueprint $t) => $t->string('kitchen_station', 20)->nullable());
        Schema::table('tenants', fn (Blueprint $t) => $t->decimal('food_service_fee_pct', 5, 2)->default(10));
        Schema::table('sales_orders', fn (Blueprint $t) => $t->unsignedBigInteger('service_fee_cents')->default(0));

        Schema::create('product_modifier_groups', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('product_id')->constrained('products')->cascadeOnDelete();
            $t->string('name', 80);
            $t->unsignedSmallInteger('min_choices')->default(0);
            $t->unsignedSmallInteger('max_choices')->default(1);
            $t->unsignedSmallInteger('position')->default(0);
            $t->timestamps();
        });
        Schema::create('product_modifiers', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('group_id')->constrained('product_modifier_groups')->cascadeOnDelete();
            $t->string('name', 80);
            $t->unsignedBigInteger('price_cents')->default(0);
            $t->boolean('active')->default(true);
            $t->unsignedSmallInteger('position')->default(0);
            $t->timestamps();
        });
        Schema::create('food_tables', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('branch_id')->constrained('branches')->cascadeOnDelete();
            $t->unsignedInteger('number');
            $t->string('name', 40)->nullable();          // ex.: "Varanda 3"
            $t->unsignedSmallInteger('seats')->default(4);
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['branch_id', 'number']);
        });
        Schema::create('food_tabs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('branch_id')->constrained('branches')->restrictOnDelete();
            $t->unsignedBigInteger('number');
            $t->foreignUuid('table_id')->nullable()->constrained('food_tables')->nullOnDelete();
            $t->string('label', 80)->nullable();          // nome do cliente ou identificação da comanda
            $t->unsignedSmallInteger('people')->default(1);
            $t->string('status', 10)->default('open');    // open | closed | canceled
            $t->decimal('service_fee_pct', 5, 2)->default(10);
            $t->uuid('sales_order_id')->nullable();
            $t->string('cancel_reason', 255)->nullable();
            $t->uuid('opened_by')->nullable();
            $t->timestamp('opened_at');
            $t->timestamp('closed_at')->nullable();
            $t->timestamps();
            $t->index(['tenant_id', 'status']);
        });
        Schema::create('food_tab_items', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('tab_id')->constrained('food_tabs')->cascadeOnDelete();
            $t->foreignUuid('product_id')->constrained('products')->restrictOnDelete();
            $t->string('description', 200);
            $t->decimal('quantity', 12, 3);
            $t->unsignedBigInteger('unit_price_cents');   // preço do produto + opções escolhidas
            $t->jsonb('modifiers')->nullable();           // [{id, group, name, price_cents}]
            $t->string('notes', 200)->nullable();
            $t->string('station', 20);
            $t->string('status', 10)->default('pending'); // pending | sent | preparing | ready | delivered | canceled
            $t->string('cancel_reason', 255)->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamp('ready_at')->nullable();
            $t->uuid('user_id')->nullable();
            $t->timestamps();
            $t->index(['tenant_id', 'status', 'station']);
        });
        $rule = 'app_is_platform() OR tenant_id = app_tenant_id()
            OR (app_tenant_id() IS NULL AND tenant_id IN (SELECT id FROM tenants WHERE reseller_id = app_reseller_id()))';
        foreach (['product_modifier_groups', 'product_modifiers', 'food_tables', 'food_tabs', 'food_tab_items'] as $table) {
            DB::unprepared("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY; CREATE POLICY {$table}_isolation ON {$table} USING ({$rule}) WITH CHECK ({$rule});");
        }
    }

    public function down(): void
    {
        foreach (['food_tab_items', 'food_tabs', 'food_tables', 'product_modifiers', 'product_modifier_groups'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('sales_orders', fn (Blueprint $t) => $t->dropColumn('service_fee_cents'));
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn('food_service_fee_pct'));
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn('kitchen_station'));
    }
};
