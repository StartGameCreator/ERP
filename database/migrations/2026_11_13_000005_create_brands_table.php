<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('brands', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('reseller_id')->unique()->constrained('resellers')->cascadeOnDelete();
            $t->string('display_name');
            $t->string('logo_path')->nullable();
            $t->string('favicon_path')->nullable();
            $t->jsonb('colors')->nullable();
            $t->string('support_email')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('brands');
    }
};
