<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 7 — estoque por filial (saldo + movimentos imutáveis), orçamentos/pedidos de venda,
 * pedidos de compra e devoluções. Quantidades em numeric(15,3); valores em centavos.
 */
return new class extends Migration
{
    private const TENANT_TABLES = [
        'document_sequences', 'stock_balances', 'stock_movements', 'sales_orders', 'sales_order_items',
        'purchase_orders', 'purchase_order_items', 'returns', 'return_items',
    ];

    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $t) {
            $t->boolean('allow_negative_stock')->default(false);
        });

        // Numeração sequencial por empresa e tipo de documento (orçamento, pedido, compra, devolução).
        Schema::create('document_sequences', function (Blueprint $t) {
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->string('key', 30);
            $t->unsignedBigInteger('last_number')->default(0);
            $t->primary(['tenant_id', 'key']);
        });

        Schema::create('stock_balances', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('branch_id')->constrained('branches')->restrictOnDelete();
            $t->foreignUuid('product_id')->constrained('products')->restrictOnDelete();
            $t->decimal('quantity', 15, 3)->default(0);
            $t->decimal('reserved', 15, 3)->default(0);
            $t->timestamps();
            $t->unique(['branch_id', 'product_id']);
            $t->index(['tenant_id', 'product_id']);
        });

        Schema::create('stock_movements', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('branch_id')->constrained('branches')->restrictOnDelete();
            $t->foreignUuid('product_id')->constrained('products')->restrictOnDelete();
            $t->string('direction', 3); // in | out
            $t->string('reason', 30);   // purchase_receipt | sale_invoice | sale_return | purchase_return | adjustment | inventory_count | transfer_in | transfer_out
            $t->decimal('quantity', 15, 3);
            $t->decimal('balance_after', 15, 3);
            $t->unsignedBigInteger('unit_cost_cents')->nullable();
            $t->string('document_type', 30)->nullable();
            $t->uuid('document_id')->nullable();
            $t->string('notes', 255)->nullable();
            $t->uuid('user_id')->nullable();
            $t->timestampTz('created_at')->useCurrent();
            // Ordem exata dos lançamentos (vários no mesmo segundo).
            $t->bigInteger('seq')->generatedAs()->always();
            $t->index(['tenant_id', 'branch_id', 'product_id', 'seq']);
            $t->index(['document_type', 'document_id']);
        });
        // Movimentos são o histórico do estoque: só se acrescenta (correção = novo movimento).
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION stock_movements_immutable() RETURNS trigger AS $$
BEGIN
    RAISE EXCEPTION 'stock_movements é append-only (% bloqueado)', TG_OP;
END;
$$ LANGUAGE plpgsql;
CREATE TRIGGER stock_movements_no_change BEFORE UPDATE OR DELETE ON stock_movements FOR EACH ROW EXECUTE FUNCTION stock_movements_immutable();
SQL);

        Schema::create('sales_orders', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('branch_id')->constrained('branches')->restrictOnDelete();
            $t->string('type', 10); // quote | order
            $t->unsignedBigInteger('number');
            // quote: draft | approved | rejected | converted · order: draft | confirmed | invoiced | canceled
            $t->string('status', 20)->default('draft');
            $t->foreignUuid('customer_id')->constrained('people')->restrictOnDelete();
            $t->foreignUuid('price_table_id')->nullable()->constrained('price_tables')->nullOnDelete();
            $t->foreignUuid('payment_method_id')->nullable()->constrained('payment_methods')->nullOnDelete();
            $t->foreignUuid('payment_term_id')->nullable()->constrained('payment_terms')->nullOnDelete();
            $t->uuid('quote_id')->nullable(); // pedido gerado a partir deste orçamento
            $t->date('issue_date');
            $t->date('valid_until')->nullable();
            $t->unsignedBigInteger('subtotal_cents')->default(0);
            $t->unsignedBigInteger('discount_cents')->default(0);
            $t->unsignedBigInteger('total_cents')->default(0);
            $t->string('notes', 1000)->nullable();
            $t->uuid('user_id')->nullable();
            $t->timestamp('confirmed_at')->nullable();
            $t->timestamp('invoiced_at')->nullable();
            $t->timestamp('canceled_at')->nullable();
            $t->timestamps();
            $t->unique(['tenant_id', 'type', 'number']);
            $t->index(['tenant_id', 'type', 'status']);
        });

        Schema::create('sales_order_items', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('sales_order_id')->constrained('sales_orders')->cascadeOnDelete();
            $t->foreignUuid('product_id')->constrained('products')->restrictOnDelete();
            $t->string('description', 200);
            $t->decimal('quantity', 15, 3);
            $t->unsignedBigInteger('unit_price_cents');
            $t->unsignedBigInteger('discount_cents')->default(0);
            $t->unsignedBigInteger('total_cents');
            $t->unsignedSmallInteger('position');
        });

        Schema::create('purchase_orders', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('branch_id')->constrained('branches')->restrictOnDelete();
            $t->unsignedBigInteger('number');
            $t->string('status', 20)->default('draft'); // draft | sent | received | canceled
            $t->foreignUuid('supplier_id')->constrained('people')->restrictOnDelete();
            $t->foreignUuid('payment_term_id')->nullable()->constrained('payment_terms')->nullOnDelete();
            $t->date('issue_date');
            $t->date('expected_date')->nullable();
            $t->unsignedBigInteger('total_cents')->default(0);
            $t->string('notes', 1000)->nullable();
            $t->uuid('user_id')->nullable();
            $t->timestamp('received_at')->nullable();
            $t->timestamp('canceled_at')->nullable();
            $t->timestamps();
            $t->unique(['tenant_id', 'number']);
            $t->index(['tenant_id', 'status']);
        });

        Schema::create('purchase_order_items', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('purchase_order_id')->constrained('purchase_orders')->cascadeOnDelete();
            $t->foreignUuid('product_id')->constrained('products')->restrictOnDelete();
            $t->string('description', 200);
            $t->decimal('quantity', 15, 3);
            $t->unsignedBigInteger('unit_cost_cents');
            $t->unsignedBigInteger('total_cents');
            $t->unsignedSmallInteger('position');
        });

        // Devolução de venda (volta ao estoque) ou de compra (sai do estoque).
        Schema::create('returns', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('branch_id')->constrained('branches')->restrictOnDelete();
            $t->string('kind', 10); // sale | purchase
            $t->unsignedBigInteger('number');
            $t->foreignUuid('sales_order_id')->nullable()->constrained('sales_orders')->restrictOnDelete();
            $t->foreignUuid('purchase_order_id')->nullable()->constrained('purchase_orders')->restrictOnDelete();
            $t->unsignedBigInteger('total_cents');
            $t->string('reason', 255);
            $t->uuid('user_id')->nullable();
            $t->timestamps();
            $t->unique(['tenant_id', 'kind', 'number']);
        });

        Schema::create('return_items', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('return_id')->constrained('returns')->cascadeOnDelete();
            $t->foreignUuid('product_id')->constrained('products')->restrictOnDelete();
            $t->decimal('quantity', 15, 3);
            $t->unsignedBigInteger('unit_amount_cents');
            $t->unsignedBigInteger('total_cents');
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
        DB::unprepared('DROP FUNCTION IF EXISTS stock_movements_immutable() CASCADE');
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn('allow_negative_stock'));
    }
};
