<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Código de verificação do domínio (registro DNS TXT) e momento da última tentativa. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domains', function (Blueprint $t) {
            $t->string('verification_token', 64)->nullable();
            $t->timestamp('last_checked_at')->nullable();
        });

        foreach (DB::table('domains')->whereNull('verification_token')->pluck('id') as $id) {
            DB::table('domains')->where('id', $id)->update(['verification_token' => Str::lower(Str::random(32))]);
        }
    }

    public function down(): void
    {
        Schema::table('domains', fn (Blueprint $t) => $t->dropColumn(['verification_token', 'last_checked_at']));
    }
};
