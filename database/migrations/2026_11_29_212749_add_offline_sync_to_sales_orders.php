<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 18 — SEUPDV off-line: cada venda feita sem internet tem um código gerado no aparelho (client_ref). Ao
 * sincronizar, o mesmo código nunca vira duas vendas (reenvio seguro). offline_sold_at guarda quando ela aconteceu.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_orders', function (Blueprint $t) {
            $t->string('client_ref', 40)->nullable();
            $t->timestamp('offline_sold_at')->nullable();
            $t->unique(['tenant_id', 'client_ref']);
        });
    }

    public function down(): void
    {
        Schema::table('sales_orders', function (Blueprint $t) {
            $t->dropUnique(['tenant_id', 'client_ref']);
            $t->dropColumn(['client_ref', 'offline_sold_at']);
        });
    }
};
