<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Localização do revendedor (UF e município IBGE), para o mapa de clientes da plataforma.
 * A localização da empresa vem da filial matriz (branches.uf / city_ibge).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('resellers', function (Blueprint $t) {
            $t->char('uf', 2)->nullable();
            $t->string('city_ibge', 7)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('resellers', fn (Blueprint $t) => $t->dropColumn(['uf', 'city_ibge']));
    }
};
