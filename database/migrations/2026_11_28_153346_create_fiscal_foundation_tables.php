<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 9.1 — fundação fiscal.
 *
 * Tabelas de referência da plataforma (iguais para todas as empresas, mantidas por importação/semeadura):
 * NCM, CEST, municípios IBGE, CFOP, CSTs, classificação CBS/IBS e alíquotas de ICMS por UF — todas com
 * vigência e fonte legal. Mais o perfil fiscal da empresa (regime com histórico) e os campos fiscais de
 * filial (estabelecimento emissor), produto e pessoa.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ---------- Referência (sem tenant_id; leitura para todos, escrita só por importação) ----------
        Schema::create('fiscal_ncms', function (Blueprint $t) {
            $t->id();
            $t->string('code', 8);           // só dígitos; capítulos/posições também ficam (para a descrição hierárquica)
            $t->unsignedTinyInteger('level'); // 2, 4, 5, 6, 7 ou 8 dígitos
            $t->string('description', 1000);
            $t->date('valid_from');
            $t->date('valid_until')->nullable();
            $t->string('legal_act', 100)->nullable();
            $t->index(['code', 'valid_from']);
            $t->index('level');
        });
        DB::statement("CREATE INDEX fiscal_ncms_description_fts ON fiscal_ncms USING gin (to_tsvector('portuguese', description))");

        Schema::create('fiscal_cests', function (Blueprint $t) {
            $t->id();
            $t->string('code', 7);
            $t->string('segment', 200)->nullable();
            $t->string('description', 1000);
            $t->jsonb('ncm_prefixes'); // NCMs/prefixos aos quais o CEST se aplica
            $t->date('valid_from');
            $t->date('valid_until')->nullable();
            $t->string('legal_act', 100)->nullable();
            $t->index('code');
        });

        Schema::create('ibge_municipalities', function (Blueprint $t) {
            $t->string('code', 7)->primary();
            $t->string('name', 120);
            $t->string('uf', 2)->index();
        });

        Schema::create('fiscal_cfops', function (Blueprint $t) {
            $t->string('code', 4)->primary();
            $t->string('description', 500);
            $t->string('direction', 3);  // in | out
            $t->string('scope', 12);     // state | interstate | foreign
            $t->date('valid_from')->nullable();
            $t->date('valid_until')->nullable();
            $t->string('legal_act', 100)->nullable();
        });

        // CST/CSOSN de ICMS, IPI, PIS, COFINS e CBS/IBS.
        Schema::create('fiscal_csts', function (Blueprint $t) {
            $t->id();
            $t->string('tax', 10);   // icms | csosn | ipi | pis_cofins | ibs_cbs
            $t->string('code', 3);
            $t->string('description', 500);
            $t->string('direction', 4)->nullable(); // in | out | both
            $t->date('valid_from')->nullable();
            $t->date('valid_until')->nullable();
            $t->string('legal_act', 100)->nullable();
            $t->unique(['tax', 'code']);
        });

        // Classificação tributária de CBS/IBS (cClassTrib), importada da tabela oficial do Portal da NF-e.
        Schema::create('fiscal_class_trib', function (Blueprint $t) {
            $t->id();
            $t->string('code', 6);
            $t->string('cst', 3);
            $t->string('description', 1000);
            $t->decimal('ibs_reduction_pct', 7, 4)->default(0);
            $t->decimal('cbs_reduction_pct', 7, 4)->default(0);
            $t->jsonb('attributes')->nullable(); // demais colunas da tabela oficial, sem perder nada
            $t->date('valid_from');
            $t->date('valid_until')->nullable();
            $t->string('legal_act', 200)->nullable();
            $t->index(['code', 'valid_from']);
        });

        // Alíquotas de ICMS: interna (uf_destination nula) ou interestadual (origem → destino), com vigência.
        Schema::create('fiscal_icms_rates', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 20);           // internal_modal | interstate | interstate_imported
            $t->string('uf_origin', 2);
            $t->string('uf_destination', 2)->nullable();
            $t->decimal('rate', 7, 4);        // percentual (19.0000 = 19%)
            $t->date('valid_from');
            $t->date('valid_until')->nullable();
            $t->string('legal_act', 200);
            $t->boolean('validated')->default(false); // conferida por contador?
            $t->string('notes', 500)->nullable();
            $t->index(['kind', 'uf_origin', 'uf_destination', 'valid_from']);
        });

        // Registro de cada importação de tabela oficial (o que entrou, de onde, quando).
        Schema::create('fiscal_reference_imports', function (Blueprint $t) {
            $t->id();
            $t->string('dataset', 30);
            $t->string('source', 500);
            $t->string('version', 200)->nullable();
            $t->unsignedInteger('rows');
            $t->timestamp('imported_at');
        });

        // ---------- Perfil fiscal da empresa (com histórico por vigência) ----------
        Schema::create('tenant_fiscal_profiles', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->date('valid_from');
            $t->date('valid_until')->nullable();
            $t->string('regime', 10);                  // mei | simples | presumido | real
            $t->unsignedTinyInteger('crt');            // CRT da NF-e: 1, 2, 3 ou 4
            $t->string('pis_cofins_regime', 15);       // cumulative | non_cumulative | simples | mei
            $t->string('irpj_period', 15);             // none | quarterly | annual_estimate
            $t->string('estimate_method', 20)->nullable(); // revenue | balance (estimativa do Lucro Real anual)
            $t->jsonb('simples_annexes')->nullable();  // anexos do Simples (I a V) das atividades
            $t->boolean('simples_sublimit_exceeded')->default(false);
            $t->string('main_cnae', 7)->nullable();
            $t->jsonb('secondary_cnaes')->nullable();
            $t->string('notes', 500)->nullable();
            $t->uuid('user_id')->nullable();
            $t->timestamps();
            $t->index(['tenant_id', 'valid_from']);
        });
        DB::statement('CREATE UNIQUE INDEX tenant_fiscal_profiles_one_open ON tenant_fiscal_profiles (tenant_id) WHERE valid_until IS NULL');
        DB::unprepared('ALTER TABLE tenant_fiscal_profiles ENABLE ROW LEVEL SECURITY;
            CREATE POLICY tenant_fiscal_profiles_isolation ON tenant_fiscal_profiles
            USING (app_is_platform() OR tenant_id = app_tenant_id() OR (app_tenant_id() IS NULL AND tenant_id IN (SELECT id FROM tenants WHERE reseller_id = app_reseller_id())))
            WITH CHECK (app_is_platform() OR tenant_id = app_tenant_id() OR (app_tenant_id() IS NULL AND tenant_id IN (SELECT id FROM tenants WHERE reseller_id = app_reseller_id())));');

        // ---------- Estabelecimento emissor = filial ----------
        Schema::table('branches', function (Blueprint $t) {
            $t->string('cnpj', 14)->nullable();
            $t->string('state_registration', 14)->nullable(); // IE (só dígitos) ou "ISENTO"
            $t->string('municipal_registration', 20)->nullable();
            $t->string('uf', 2)->nullable();
            $t->string('city_ibge', 7)->nullable();
        });
        DB::statement('CREATE UNIQUE INDEX branches_cnpj_unique ON branches (cnpj) WHERE cnpj IS NOT NULL AND deleted_at IS NULL');

        // ---------- Produto e pessoa ----------
        Schema::table('products', function (Blueprint $t) {
            $t->string('ex_tipi', 3)->nullable();
            $t->string('sped_item_type', 2)->nullable(); // tipo do item no SPED (00 revenda, 04 produto acabado, 07 uso e consumo…)
            $t->string('class_trib', 6)->nullable();     // classificação CBS/IBS padrão do item
        });

        Schema::table('people', function (Blueprint $t) {
            $t->unsignedTinyInteger('ie_indicator')->nullable(); // indIEDest: 1 contribuinte, 2 isento, 9 não contribuinte
            $t->boolean('final_consumer')->default(false);
            $t->boolean('simples_optant')->default(false);       // fornecedor do Simples (crédito de ICMS limitado ao destacado)
            $t->string('suframa', 9)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('people', fn (Blueprint $t) => $t->dropColumn(['ie_indicator', 'final_consumer', 'simples_optant', 'suframa']));
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn(['ex_tipi', 'sped_item_type', 'class_trib']));
        DB::statement('DROP INDEX IF EXISTS branches_cnpj_unique');
        Schema::table('branches', fn (Blueprint $t) => $t->dropColumn(['cnpj', 'state_registration', 'municipal_registration', 'uf', 'city_ibge']));
        Schema::dropIfExists('tenant_fiscal_profiles');
        foreach (['fiscal_reference_imports', 'fiscal_icms_rates', 'fiscal_class_trib', 'fiscal_csts', 'fiscal_cfops', 'ibge_municipalities', 'fiscal_cests', 'fiscal_ncms'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
