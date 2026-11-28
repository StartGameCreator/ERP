<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 9.4 — documentos fiscais eletrônicos (NF-e 55 e NFC-e 65).
 *
 * fiscal_emitters: configuração de emissão POR FILIAL (cada filial é um estabelecimento com CNPJ próprio):
 *   ambiente, séries e próximo número de cada modelo, CSC da NFC-e e o certificado A1 — o arquivo e a senha
 *   ficam criptografados com a APP_KEY (nunca em texto puro, nunca na API).
 * fiscal_documents: cada nota, com chave de acesso, situação, XML assinado e XML autorizado (procNFe).
 * fiscal_document_events: cancelamento, carta de correção, EPEC… com o XML enviado e a resposta da SEFAZ.
 * fiscal_number_gaps: inutilizações de numeração.
 */
return new class extends Migration
{
    private const TABLES = ['fiscal_emitters', 'fiscal_documents', 'fiscal_document_events', 'fiscal_number_gaps'];

    public function up(): void
    {
        Schema::create('fiscal_emitters', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('branch_id')->unique()->constrained('branches')->cascadeOnDelete();
            $t->unsignedTinyInteger('environment')->default(2); // tpAmb: 1 produção, 2 homologação
            $t->unsignedSmallInteger('nfe_series')->default(1);
            $t->unsignedBigInteger('nfe_next_number')->default(1);
            $t->unsignedSmallInteger('nfce_series')->default(1);
            $t->unsignedBigInteger('nfce_next_number')->default(1);
            $t->string('csc_id', 6)->nullable();
            $t->text('csc_token')->nullable();            // criptografado
            $t->text('certificate_pfx')->nullable();      // criptografado (base64 do .pfx)
            $t->text('certificate_password')->nullable(); // criptografado
            $t->string('certificate_subject', 255)->nullable();
            $t->string('certificate_cnpj', 14)->nullable();
            $t->timestamp('certificate_valid_from')->nullable();
            $t->timestamp('certificate_valid_until')->nullable();
            // Contingência ativa (tpEmis): null = normal; 6/7 SVC-AN/SVC-RS (NF-e); 9 offline (NFC-e); 4 EPEC.
            $t->unsignedTinyInteger('contingency_type')->nullable();
            $t->string('contingency_reason', 256)->nullable();
            $t->timestamp('contingency_started_at')->nullable();
            $t->timestamps();
        });

        Schema::create('fiscal_documents', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('branch_id')->constrained('branches')->restrictOnDelete();
            $t->unsignedTinyInteger('model');            // 55 NF-e | 65 NFC-e
            $t->unsignedSmallInteger('series');
            $t->unsignedBigInteger('number');
            $t->string('access_key', 44)->unique();
            $t->unsignedTinyInteger('environment');
            $t->unsignedTinyInteger('emission_type')->default(1); // tpEmis
            // signed (pronta para envio) | processing | authorized | rejected | denied | canceled | contingency
            $t->string('status', 12);
            $t->string('source_type', 20)->nullable();   // sales_order
            $t->uuid('source_id')->nullable();
            $t->foreignUuid('operation_id')->nullable()->constrained('fiscal_operations')->nullOnDelete();
            $t->string('recipient_name', 200)->nullable();
            $t->string('recipient_document', 14)->nullable();
            $t->unsignedBigInteger('total_cents');
            $t->timestamp('issued_at');
            $t->longText('xml');                          // assinado
            $t->longText('authorized_xml')->nullable();   // nfeProc (NF-e + protocolo)
            $t->string('receipt', 20)->nullable();        // nRec
            $t->string('protocol', 20)->nullable();       // nProt
            $t->unsignedSmallInteger('status_code')->nullable(); // cStat
            $t->string('status_message', 255)->nullable();       // xMotivo
            $t->timestamp('authorized_at')->nullable();
            $t->timestamp('canceled_at')->nullable();
            $t->uuid('user_id')->nullable();
            $t->timestamps();
            $t->unique(['branch_id', 'model', 'series', 'number']);
            $t->index(['source_type', 'source_id']);
            $t->index(['tenant_id', 'status']);
        });

        Schema::create('fiscal_document_events', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('document_id')->constrained('fiscal_documents')->cascadeOnDelete();
            $t->string('type', 12);                      // cancel | cce | epec | status
            $t->unsignedSmallInteger('sequence')->default(1);
            $t->jsonb('payload')->nullable();             // justificativa, correção…
            $t->longText('request_xml')->nullable();
            $t->longText('response_xml')->nullable();
            $t->string('status', 12);                    // pending | registered | rejected
            $t->unsignedSmallInteger('status_code')->nullable();
            $t->string('status_message', 255)->nullable();
            $t->string('protocol', 20)->nullable();
            $t->uuid('user_id')->nullable();
            $t->timestamps();
        });

        Schema::create('fiscal_number_gaps', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('branch_id')->constrained('branches')->restrictOnDelete();
            $t->unsignedTinyInteger('model');
            $t->unsignedSmallInteger('series');
            $t->unsignedBigInteger('number_from');
            $t->unsignedBigInteger('number_to');
            $t->string('reason', 255);
            $t->string('status', 12);                    // pending | registered | rejected
            $t->unsignedSmallInteger('status_code')->nullable();
            $t->string('status_message', 255)->nullable();
            $t->string('protocol', 20)->nullable();
            $t->longText('response_xml')->nullable();
            $t->uuid('user_id')->nullable();
            $t->timestamps();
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
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
    }
};
