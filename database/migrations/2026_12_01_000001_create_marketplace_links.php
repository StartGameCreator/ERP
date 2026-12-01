<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Integração com o marketplace: vínculo 1:1 entre uma loja do marketplace e uma empresa do ERP.
 * store_ref é o id da loja lá; integration_user_id é o usuário técnico dono do token da API de integração;
 * webhook_url (cifrada) é para onde o ERP avisa mudanças de estoque e produtos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketplace_links', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->unique()->constrained('tenants')->cascadeOnDelete();
            $t->string('store_ref', 64)->unique();
            $t->foreignUuid('integration_user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->text('webhook_url')->nullable();
            $t->boolean('active')->default(true);
            $t->timestamp('last_notified_at')->nullable();
            $t->text('last_error')->nullable();
            $t->timestamps();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
ALTER TABLE marketplace_links ENABLE ROW LEVEL SECURITY;
CREATE POLICY marketplace_links_isolation ON marketplace_links
    USING (app_is_platform() OR tenant_id = app_tenant_id())
    WITH CHECK (app_is_platform() OR tenant_id = app_tenant_id());
SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('marketplace_links');
    }
};
