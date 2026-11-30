<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 9.4C — ISS e NFS-e (Padrão Nacional).
 *
 * products: item da lista da LC 116/2003 ("01.07"), código de tributação nacional (cTribNac, 6 dígitos), NBS e as
 *   retenções federais que o serviço sofre quando o tomador é pessoa jurídica (escolhidas com o contador).
 * fiscal_rules: duas condições novas para o ISS — município de incidência (IBGE) e item da LC 116.
 * fiscal_emitters: série e numeração da DPS (Declaração de Prestação de Serviço) da filial.
 * fiscal_documents: a chave da NFS-e nacional tem 50 dígitos (a da NF-e, 44).
 * sales_orders.withheld_cents: tributos retidos pelo tomador (ISS, PIS/COFINS/CSLL, IRRF, INSS): o título a receber
 *   é o total menos as retenções.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->string('service_code', 5)->nullable();      // item da LC 116 (NN.NN)
            $t->string('national_tax_code', 6)->nullable(); // cTribNac
            $t->string('nbs', 9)->nullable();
            $t->jsonb('federal_retentions')->nullable();    // ["pis_cofins_csll", "irrf_1_5" | "irrf_1", "inss"]
        });
        Schema::table('fiscal_rules', function (Blueprint $t) {
            $t->string('municipality', 7)->nullable();
            $t->string('service_code', 5)->nullable();
        });
        Schema::table('fiscal_emitters', function (Blueprint $t) {
            $t->unsignedInteger('nfse_series')->default(1);
            $t->unsignedBigInteger('nfse_next_number')->default(1);
        });
        DB::statement('ALTER TABLE fiscal_documents ALTER COLUMN access_key TYPE varchar(50)');
        DB::statement('ALTER TABLE fiscal_documents ALTER COLUMN previous_access_key TYPE varchar(50)');
        Schema::table('sales_orders', function (Blueprint $t) {
            $t->unsignedBigInteger('withheld_cents')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('sales_orders', fn (Blueprint $t) => $t->dropColumn('withheld_cents'));
        Schema::table('fiscal_emitters', fn (Blueprint $t) => $t->dropColumn(['nfse_series', 'nfse_next_number']));
        Schema::table('fiscal_rules', fn (Blueprint $t) => $t->dropColumn(['municipality', 'service_code']));
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn(['service_code', 'national_tax_code', 'nbs', 'federal_retentions']));
    }
};
