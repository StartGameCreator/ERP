<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_profiles', function (Blueprint $t) {
            $t->foreignUuid('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $t->string('phone', 30)->nullable();
            $t->string('locale', 10)->default('pt_BR');
            $t->string('timezone', 64)->default('America/Sao_Paulo');
            $t->string('avatar_path')->nullable();
            $t->jsonb('preferences')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_profiles');
    }
};
