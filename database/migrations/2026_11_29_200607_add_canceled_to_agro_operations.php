<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Fase 15 — Agro: operação estornada (lançada por engano) fica no caderno com o motivo, e o estoque volta. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agro_operations', function (Blueprint $t) {
            $t->timestamp('canceled_at')->nullable();
            $t->string('cancel_reason', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('agro_operations', fn (Blueprint $t) => $t->dropColumn(['canceled_at', 'cancel_reason']));
    }
};
