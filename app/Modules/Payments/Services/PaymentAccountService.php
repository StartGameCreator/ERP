<?php

namespace App\Modules\Payments\Services;

use App\Modules\Payments\Gateways\GatewayUnavailable;
use App\Modules\Payments\Gateways\PaymentGateway;
use App\Modules\Payments\Models\PaymentAccount;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Validation\ValidationException;

/**
 * Conta de recebimento de quem está logado: a empresa (contas a receber), o revendedor (faturas das empresas dele)
 * ou a plataforma (faturas dos revendedores). Uma por provedor.
 */
class PaymentAccountService
{
    public const PROVIDER = 'mercadopago';

    public function __construct(private TenantContext $context, private PaymentGateway $gateway) {}

    /** @return array{tenant_id: ?string, reseller_id: ?string} */
    public function owner(): array
    {
        if ($this->context->tenantId() !== null) {
            return ['tenant_id' => $this->context->tenantId(), 'reseller_id' => null];
        }

        return ['tenant_id' => null, 'reseller_id' => $this->context->isPlatform() ? null : $this->context->resellerId()];
    }

    public function current(): ?PaymentAccount
    {
        return self::of($this->owner()['tenant_id'], $this->owner()['reseller_id']);
    }

    /** Conta de quem vende (empresa, revendedor ou plataforma). */
    public static function of(?string $tenantId, ?string $resellerId): ?PaymentAccount
    {
        $query = PaymentAccount::query()->where('provider', self::PROVIDER);
        if ($tenantId !== null) {
            return $query->where('tenant_id', $tenantId)->first();
        }

        return $query->whereNull('tenant_id')->when($resellerId, fn ($q, $r) => $q->where('reseller_id', $r), fn ($q) => $q->whereNull('reseller_id'))->first();
    }

    /** @param  array<string, mixed>  $data  credenciais vazias = mantém as guardadas */
    public function save(array $data): PaymentAccount
    {
        $owner = $this->owner();
        if ($owner['tenant_id'] !== null && empty($data['financial_account_id'])) {
            throw ValidationException::withMessages(['financial_account_id' => 'Escolha a conta financeira onde os recebimentos entram.']);
        }
        $account = $this->current() ?? new PaymentAccount($owner + ['provider' => self::PROVIDER]);
        foreach (['access_token', 'webhook_secret'] as $secret) {
            if (($data[$secret] ?? '') === '') {
                unset($data[$secret]);
            }
        }
        $account->fill($data);
        if (! $account->hasToken() && ! isset($data['access_token'])) {
            throw ValidationException::withMessages(['access_token' => 'Informe o access token do Mercado Pago.']);
        }
        $account->save();

        return $account;
    }

    /** Testa a credencial no provedor e guarda o resultado. */
    public function check(PaymentAccount $account): PaymentAccount
    {
        try {
            $result = $this->gateway->check($account);
        } catch (GatewayUnavailable $e) {
            $result = ['ok' => false, 'message' => $e->getMessage()];
        }
        $account->forceFill(['last_check_status' => $result['ok'] ? 'ok' : 'error', 'last_check_message' => mb_substr($result['message'], 0, 255), 'last_check_at' => now()])->save();

        return $account;
    }

    /** @return array<string, mixed> sem segredos */
    public static function present(?PaymentAccount $a): ?array
    {
        if ($a === null) {
            return null;
        }

        return [
            'id' => $a->id, 'provider' => $a->provider, 'environment' => $a->environment, 'public_key' => $a->public_key,
            'has_access_token' => $a->hasToken(), 'has_webhook_secret' => $a->getRawOriginal('webhook_secret') !== null,
            'financial_account_id' => $a->financial_account_id, 'methods' => $a->methods ?? [], 'boleto_days' => $a->boleto_days, 'pix_minutes' => $a->pix_minutes,
            'active' => $a->active, 'webhook_url' => self::webhookUrl($a),
            'last_check' => $a->last_check_at ? ['status' => $a->last_check_status, 'message' => $a->last_check_message, 'at' => $a->last_check_at->toIso8601String()] : null,
        ];
    }

    /** Endereço que o provedor chama a cada pagamento (cadastrado no painel do Mercado Pago). */
    public static function webhookUrl(PaymentAccount $account): string
    {
        return rtrim((string) config('app.url'), '/')."/api/v1/webhooks/payments/{$account->provider}/{$account->id}";
    }
}
