<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('domains', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('reseller_id')->constrained('resellers')->cascadeOnDelete();
            $t->string('hostname')->unique();
            $t->boolean('is_primary')->default(false);
            $t->timestamp('verified_at')->nullable();
            $t->timestamps();

            $t->index('reseller_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('domains');
    }
};
