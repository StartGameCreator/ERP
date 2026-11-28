<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('reseller_id')->nullable()->constrained('resellers')->cascadeOnDelete();
            $t->foreignUuid('tenant_id')->nullable()->constrained('tenants')->cascadeOnDelete();
            $t->string('name');
            $t->string('slug', 100);
            $t->string('scope', 20)->default('tenant'); // platform | reseller | tenant
            $t->string('description')->nullable();
            $t->boolean('is_system')->default(false);
            $t->timestamps();

            $t->index('tenant_id');
            $t->index('reseller_id');
        });
        // Unicidade do slug: papéis do sistema (sem tenant) e papéis por tenant.
        DB::statement('CREATE UNIQUE INDEX roles_slug_system_unique ON roles (slug) WHERE tenant_id IS NULL AND reseller_id IS NULL');
        DB::statement('CREATE UNIQUE INDEX roles_slug_tenant_unique ON roles (tenant_id, slug) WHERE tenant_id IS NOT NULL');

        Schema::create('permissions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('code', 100)->unique();
            $t->string('module', 50)->index();
            $t->string('description')->nullable();
            $t->timestamps();
        });

        Schema::create('role_permissions', function (Blueprint $t) {
            $t->foreignUuid('role_id')->constrained('roles')->cascadeOnDelete();
            $t->foreignUuid('permission_id')->constrained('permissions')->cascadeOnDelete();
            $t->primary(['role_id', 'permission_id']);
            $t->index('permission_id');
        });

        Schema::create('user_roles', function (Blueprint $t) {
            $t->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $t->foreignUuid('role_id')->constrained('roles')->cascadeOnDelete();
            $t->primary(['user_id', 'role_id']);
            $t->index('role_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_roles');
        Schema::dropIfExists('role_permissions');
        Schema::dropIfExists('permissions');
        Schema::dropIfExists('roles');
    }
};
