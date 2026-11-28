<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 9.5 — notas de entrada (XML da NF-e do fornecedor).
 *
 * inbound_documents / inbound_document_items: a nota importada como veio (com o XML) e, por item, o vínculo com o
 * produto, a conversão de unidade, os créditos calculados pelo regime da empresa e o custo líquido de estoque.
 * supplier_products: memória do vínculo "código do fornecedor → produto" para as próximas notas.
 * purchase_orders ganha a origem (manual | xml), a chave da nota e o total a pagar (vNF), que pode diferir do custo.
 */
return new class extends Migration
{
    private const TABLES = ['inbound_documents', 'inbound_document_items', 'supplier_products'];

    public function up(): void
    {
        Schema::create('inbound_documents', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('branch_id')->constrained('branches')->restrictOnDelete();
            $t->string('access_key', 44);
            $t->unsignedTinyInteger('model');
            $t->unsignedSmallInteger('series');
            $t->unsignedBigInteger('number');
            $t->timestamp('issued_at');
            $t->string('operation_name', 60)->nullable();       // natOp
            $t->foreignUuid('supplier_id')->constrained('people')->restrictOnDelete();
            $t->string('supplier_document', 14);
            $t->string('supplier_name', 200);
            $t->string('supplier_uf', 2)->nullable();
            $t->unsignedTinyInteger('supplier_crt')->nullable(); // 1/2/4 Simples/MEI, 3 normal
            $t->unsignedBigInteger('products_cents');
            $t->unsignedBigInteger('total_cents');               // vNF (a pagar)
            $t->jsonb('totals')->nullable();                     // ICMS, ST, IPI, frete… como na nota
            $t->jsonb('installments')->nullable();               // duplicatas (nDup, dVenc, vDup)
            $t->string('protocol', 20)->nullable();              // nProt da autorização
            $t->boolean('authorized')->default(false);           // veio com protocolo de autorização (cStat 100/150)
            // pending (aguardando vínculo/conferência) | received | discarded
            $t->string('status', 10)->default('pending');
            $t->foreignUuid('purchase_order_id')->nullable()->constrained('purchase_orders')->nullOnDelete();
            $t->jsonb('divergences')->nullable();
            $t->longText('xml');
            $t->uuid('user_id')->nullable();
            $t->timestamp('received_at')->nullable();
            $t->timestamps();
            $t->unique(['tenant_id', 'access_key']);
            $t->index(['tenant_id', 'status']);
        });

        Schema::create('inbound_document_items', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('inbound_document_id')->constrained('inbound_documents')->cascadeOnDelete();
            $t->unsignedSmallInteger('position');                // nItem
            $t->string('supplier_code', 60);                     // cProd
            $t->string('description', 120);
            $t->string('gtin', 14)->nullable();
            $t->string('ncm', 8)->nullable();
            $t->string('cest', 7)->nullable();
            $t->string('cfop', 4);
            $t->string('unit', 6);                               // uCom
            $t->decimal('quantity', 15, 4);                      // qCom
            $t->unsignedBigInteger('gross_cents');               // vProd
            $t->unsignedBigInteger('discount_cents')->default(0);
            $t->unsignedBigInteger('freight_cents')->default(0);
            $t->unsignedBigInteger('insurance_cents')->default(0);
            $t->unsignedBigInteger('other_cents')->default(0);
            $t->jsonb('taxes');                                  // tributos destacados pelo fornecedor
            $t->foreignUuid('product_id')->nullable()->constrained('products')->nullOnDelete();
            $t->decimal('conversion_factor', 12, 6)->default(1); // 1 unidade do fornecedor = N unidades nossas
            $t->jsonb('credits')->nullable();                    // créditos pelo regime da empresa (centavos) + natureza
            $t->unsignedBigInteger('cost_cents')->nullable();    // custo total do item para o estoque (líquido)
            $t->timestamps();
        });

        Schema::create('supplier_products', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('supplier_id')->constrained('people')->cascadeOnDelete();
            $t->string('supplier_code', 60);
            $t->foreignUuid('product_id')->constrained('products')->cascadeOnDelete();
            $t->decimal('conversion_factor', 12, 6)->default(1);
            $t->timestamps();
            $t->unique(['tenant_id', 'supplier_id', 'supplier_code']);
        });

        Schema::table('purchase_orders', function (Blueprint $t) {
            $t->string('source', 6)->default('manual');           // manual | xml
            $t->string('invoice_key', 44)->nullable();            // chave da NF-e de entrada
            $t->unsignedBigInteger('payable_cents')->nullable();   // total a pagar (vNF); nulo = total_cents
        });

        foreach (self::TABLES as $table) {
            $rule = 'app_is_platform() OR tenant_id = app_tenant_id()
                OR (app_tenant_id() IS NULL AND tenant_id IN (SELECT id FROM tenants WHERE reseller_id = app_reseller_id()))';
            DB::unprepared("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY;
                CREATE POLICY {$table}_isolation ON {$table} USING ({$rule}) WITH CHECK ({$rule});");
        }
    }

    public function down(): void
    {
        Schema::table('purchase_orders', fn (Blueprint $t) => $t->dropColumn(['source', 'invoice_key', 'payable_cents']));
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
    }
};
