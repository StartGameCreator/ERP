<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Limites por revendedor e por empresa (null = sem limite) e tema padrão da marca. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('resellers', function (Blueprint $t) {
            $t->unsignedInteger('max_tenants')->nullable();
        });

        Schema::table('tenants', function (Blueprint $t) {
            $t->unsignedInteger('max_users')->nullable();
            $t->unsignedInteger('max_branches')->nullable();
        });

        Schema::table('brands', function (Blueprint $t) {
            $t->string('default_theme', 10)->default('system'); // light | dark | system
        });
    }

    public function down(): void
    {
        Schema::table('brands', fn (Blueprint $t) => $t->dropColumn('default_theme'));
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn(['max_users', 'max_branches']));
        Schema::table('resellers', fn (Blueprint $t) => $t->dropColumn('max_tenants'));
    }
};
