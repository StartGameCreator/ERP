<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 10A — HUB de pagamentos.
 *
 * payment_accounts: a conta de recebimento de quem vende — empresa (tenant_id), revendedor (reseller_id) ou a
 *   plataforma (ambos nulos). Provedor (mercadopago), ambiente, credenciais criptografadas e, na empresa, a conta
 *   financeira onde as baixas entram.
 * payment_charges: cada cobrança gerada (Pix, boleto ou link de cartão) para um título a receber ou uma fatura da
 *   plataforma, com o que o cliente precisa para pagar (QR, linha digitável, links) e a situação no provedor.
 *   customer_* = quem paga (a empresa ou o revendedor que recebe a fatura), que só pode LER a cobrança.
 * payment_webhooks: avisos recebidos dos provedores (endpoint público). Só guarda e enfileira; o processamento
 *   confere a assinatura e consulta o pagamento no provedor. Sem dados de empresa: sem RLS.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_accounts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->nullable()->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('reseller_id')->nullable()->constrained('resellers')->cascadeOnDelete();
            $t->string('provider', 20);                  // mercadopago
            $t->string('environment', 10)->default('sandbox'); // sandbox | production
            $t->text('access_token')->nullable();        // criptografado
            $t->string('public_key', 120)->nullable();
            $t->text('webhook_secret')->nullable();      // criptografado
            $t->foreignUuid('financial_account_id')->nullable()->constrained('financial_accounts')->nullOnDelete();
            $t->jsonb('methods');                        // ["pix", "boleto", "card_link"]
            $t->unsignedSmallInteger('boleto_days')->default(3);
            $t->unsignedSmallInteger('pix_minutes')->default(1440);
            $t->boolean('active')->default(true);
            $t->string('last_check_status', 20)->nullable();
            $t->string('last_check_message', 255)->nullable();
            $t->timestamp('last_check_at')->nullable();
            $t->timestamps();
        });
        DB::statement("CREATE UNIQUE INDEX payment_accounts_owner ON payment_accounts ((coalesce(tenant_id::text, '')), (coalesce(reseller_id::text, '')), provider)");

        Schema::create('payment_charges', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->nullable()->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('reseller_id')->nullable()->constrained('resellers')->cascadeOnDelete();
            $t->foreignUuid('account_id')->constrained('payment_accounts')->restrictOnDelete();
            $t->string('payable_type', 20);              // title | invoice
            $t->uuid('payable_id');
            $t->uuid('customer_tenant_id')->nullable();
            $t->uuid('customer_reseller_id')->nullable();
            $t->string('method', 12);                    // pix | boleto | card_link
            $t->unsignedBigInteger('amount_cents');
            $t->string('status', 12)->default('pending'); // pending | paid | canceled | expired | failed | refunded
            $t->string('provider_id', 80)->nullable();   // id do pagamento (Pix/boleto) ou da preferência (link)
            $t->string('provider_status', 40)->nullable();
            $t->text('pix_code')->nullable();            // copia e cola
            $t->text('pix_qr_base64')->nullable();
            $t->string('boleto_url', 500)->nullable();
            $t->string('boleto_barcode', 80)->nullable();
            $t->string('checkout_url', 500)->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->unsignedBigInteger('paid_cents')->nullable();
            $t->unsignedBigInteger('fee_cents')->nullable();
            $t->uuid('settlement_id')->nullable();
            $t->string('error', 500)->nullable();
            $t->timestamp('next_check_at')->nullable();
            $t->uuid('user_id')->nullable();
            $t->timestamps();
            $t->index(['payable_type', 'payable_id']);
            $t->index(['status', 'next_check_at']);
        });

        Schema::create('payment_webhooks', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('provider', 20);
            $t->uuid('account_id')->nullable();
            $t->jsonb('headers');
            $t->jsonb('query');
            $t->longText('body');
            $t->string('status', 12)->default('received'); // received | processed | ignored | rejected | failed
            $t->string('message', 500)->nullable();
            $t->timestamp('processed_at')->nullable();
            $t->timestamps();
        });

        $owner = 'app_is_platform() OR tenant_id = app_tenant_id()
            OR (app_tenant_id() IS NULL AND (reseller_id = app_reseller_id() OR tenant_id IN (SELECT id FROM tenants WHERE reseller_id = app_reseller_id())))';
        $customer = 'customer_tenant_id = app_tenant_id() OR (app_tenant_id() IS NULL AND customer_reseller_id = app_reseller_id())';
        DB::unprepared("
            ALTER TABLE payment_accounts ENABLE ROW LEVEL SECURITY;
            CREATE POLICY payment_accounts_isolation ON payment_accounts USING ({$owner}) WITH CHECK ({$owner});
            ALTER TABLE payment_charges ENABLE ROW LEVEL SECURITY;
            CREATE POLICY payment_charges_owner ON payment_charges USING ({$owner}) WITH CHECK ({$owner});
            CREATE POLICY payment_charges_customer_read ON payment_charges FOR SELECT USING ({$customer});
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_webhooks');
        Schema::dropIfExists('payment_charges');
        Schema::dropIfExists('payment_accounts');
    }
};
