<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * O Laravel cria users/sessions/personal_access_tokens com ID numérico.
 * A plataforma usa UUID. Recria essas tabelas (só se estiverem vazias).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['users', 'personal_access_tokens'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->count() > 0) {
                throw new RuntimeException("A tabela {$table} contém dados; recriação abortada para não perder informações.");
            }
        }

        Schema::dropIfExists('sessions');
        Schema::dropIfExists('personal_access_tokens');
        Schema::dropIfExists('users');

        Schema::create('users', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('reseller_id')->nullable()->constrained('resellers')->restrictOnDelete();
            $t->foreignUuid('tenant_id')->nullable()->constrained('tenants')->restrictOnDelete();
            $t->string('name');
            $t->string('email')->unique();
            $t->timestamp('email_verified_at')->nullable();
            $t->string('password');
            $t->text('mfa_secret')->nullable();
            $t->text('mfa_recovery_codes')->nullable();
            $t->timestamp('mfa_enabled_at')->nullable();
            $t->unsignedBigInteger('mfa_last_used_step')->nullable();
            $t->boolean('is_platform_admin')->default(false);
            $t->string('status', 20)->default('active');
            $t->timestamp('last_login_at')->nullable();
            $t->string('last_login_ip', 45)->nullable();
            $t->rememberToken();
            $t->timestamps();
            $t->softDeletes();

            $t->index('reseller_id');
            $t->index('tenant_id');
            $t->index('status');
        });

        Schema::create('sessions', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->uuid('user_id')->nullable()->index();
            $t->string('ip_address', 45)->nullable();
            $t->text('user_agent')->nullable();
            $t->longText('payload');
            $t->integer('last_activity')->index();
        });

        Schema::create('personal_access_tokens', function (Blueprint $t) {
            $t->id();
            $t->uuidMorphs('tokenable');
            $t->text('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable()->index();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        // Não reversível: o desenho numérico original não é restaurado.
    }
};
