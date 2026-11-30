<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 9.4B — transmissão à SEFAZ.
 *
 * fiscal_documents: tentativas de envio (com a próxima tentativa agendada e o último erro de comunicação) e a chave
 *   anterior quando a NFC-e é refeita em contingência off-line (mesmo número, outra chave).
 * fiscal_emitters: contingency_* passa a valer só para a NF-e (4 EPEC, 6 SVC-AN, 7 SVC-RS); a NFC-e tem o seu
 *   modo off-line (tpEmis 9) ligado à mão, além do automático quando a SEFAZ não responde na hora da venda.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fiscal_documents', function (Blueprint $t) {
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->timestamp('next_attempt_at')->nullable();
            $t->string('last_error', 1000)->nullable();
            $t->string('previous_access_key', 44)->nullable();
            $t->index(['status', 'next_attempt_at']);
        });
        Schema::table('fiscal_emitters', function (Blueprint $t) {
            $t->timestamp('nfce_offline_since')->nullable();
            $t->string('nfce_offline_reason', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('fiscal_emitters', fn (Blueprint $t) => $t->dropColumn(['nfce_offline_since', 'nfce_offline_reason']));
        Schema::table('fiscal_documents', function (Blueprint $t) {
            $t->dropIndex(['status', 'next_attempt_at']);
            $t->dropColumn(['attempts', 'next_attempt_at', 'last_error', 'previous_access_key']);
        });
    }
};
