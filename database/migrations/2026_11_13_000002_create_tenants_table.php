<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('reseller_id')->constrained('resellers')->restrictOnDelete();
            $t->string('legal_name');
            $t->string('trade_name')->nullable();
            $t->string('tax_id', 20)->nullable();
            $t->string('status', 20)->default('active');
            $t->string('timezone', 64)->default('America/Sao_Paulo');
            $t->timestamps();
            $t->softDeletes();

            $t->index('reseller_id');
            $t->index('status');
            $t->unique(['reseller_id', 'tax_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};
