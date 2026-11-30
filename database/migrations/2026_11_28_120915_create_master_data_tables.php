<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 6 — cadastros-base da empresa (valem para todas as filiais e verticais):
 * tabelas de apoio, pessoas, produtos/serviços e tabelas de preço. Valores em centavos.
 */
return new class extends Migration
{
    /** Tabelas com dados da empresa: todas recebem a política de isolamento (RLS). */
    private const TENANT_TABLES = ['units', 'categories', 'payment_methods', 'payment_terms', 'people', 'products', 'price_tables', 'price_table_items'];

    public function up(): void
    {
        Schema::create('units', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->string('code', 10);
            $t->string('name', 60);
            $t->unsignedTinyInteger('decimals')->default(0); // casas decimais da quantidade
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['tenant_id', 'code']);
        });

        Schema::create('categories', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->uuid('parent_id')->nullable();
            $t->string('name', 80);
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->index(['tenant_id', 'parent_id']);
        });
        // Autorreferência só depois da chave primária existir.
        Schema::table('categories', fn (Blueprint $t) => $t->foreign('parent_id')->references('id')->on('categories')->nullOnDelete());
        DB::statement('CREATE UNIQUE INDEX categories_name_unique ON categories (tenant_id, lower(name), coalesce(parent_id, \'00000000-0000-0000-0000-000000000000\'::uuid))');

        Schema::create('payment_methods', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->string('name', 60);
            $t->string('type', 20); // cash | pix | credit_card | debit_card | boleto | transfer | other
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['tenant_id', 'name']);
        });

        Schema::create('payment_terms', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->string('name', 60);
            $t->jsonb('installments'); // dias de cada parcela a partir da venda, ex.: [0] ou [30, 60, 90]
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['tenant_id', 'name']);
        });

        Schema::create('people', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->string('kind', 10); // individual | company
            $t->string('name', 200);
            $t->string('trade_name', 200)->nullable();
            $t->string('document', 14)->nullable(); // CPF (11) ou CNPJ (14), só dígitos
            $t->string('state_registration', 20)->nullable();
            $t->string('municipal_registration', 20)->nullable();
            $t->jsonb('roles'); // customer | supplier | carrier
            $t->string('email')->nullable();
            $t->string('phone', 30)->nullable();
            $t->string('zip', 8)->nullable();
            $t->string('street', 150)->nullable();
            $t->string('number', 20)->nullable();
            $t->string('complement', 100)->nullable();
            $t->string('district', 100)->nullable();
            $t->string('city', 100)->nullable();
            $t->string('city_ibge', 7)->nullable();
            $t->string('state', 2)->nullable();
            $t->string('notes', 1000)->nullable();
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->softDeletes();
            $t->index(['tenant_id', 'name']);
        });
        DB::statement('CREATE UNIQUE INDEX people_document_unique ON people (tenant_id, document) WHERE document IS NOT NULL AND deleted_at IS NULL');
        DB::statement('CREATE INDEX people_roles_gin ON people USING gin (roles)');

        Schema::create('products', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->string('type', 10); // product | service
            $t->string('code', 40);
            $t->string('name', 200);
            $t->string('description', 1000)->nullable();
            $t->foreignUuid('unit_id')->constrained('units')->restrictOnDelete();
            $t->foreignUuid('category_id')->nullable()->constrained('categories')->nullOnDelete();
            $t->string('barcode', 14)->nullable(); // GTIN-8/12/13/14
            $t->string('ncm', 8)->nullable();
            $t->string('cest', 7)->nullable();
            $t->unsignedTinyInteger('origin')->default(0); // origem da mercadoria (0–8)
            $t->unsignedBigInteger('cost_cents')->nullable();
            $t->unsignedBigInteger('price_cents')->default(0); // preço base de venda
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->softDeletes();
            $t->index(['tenant_id', 'name']);
        });
        DB::statement('CREATE UNIQUE INDEX products_code_unique ON products (tenant_id, lower(code)) WHERE deleted_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX products_barcode_unique ON products (tenant_id, barcode) WHERE barcode IS NOT NULL AND deleted_at IS NULL');

        Schema::create('price_tables', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->string('name', 60);
            $t->boolean('is_default')->default(false);
            $t->date('valid_from')->nullable();
            $t->date('valid_until')->nullable();
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['tenant_id', 'name']);
        });
        DB::statement('CREATE UNIQUE INDEX price_tables_one_default ON price_tables (tenant_id) WHERE is_default');

        Schema::create('price_table_items', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('price_table_id')->constrained('price_tables')->cascadeOnDelete();
            $t->foreignUuid('product_id')->constrained('products')->cascadeOnDelete();
            $t->unsignedBigInteger('price_cents');
            $t->timestamps();
            $t->unique(['price_table_id', 'product_id']);
        });

        // Mesma regra das filiais: a empresa vê o que é dela; o revendedor, o das suas empresas.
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
    }
};
