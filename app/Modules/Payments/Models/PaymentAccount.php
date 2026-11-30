<?php

namespace App\Modules\Payments\Models;

use App\Modules\Audit\Concerns\Auditable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Conta de recebimento num provedor (Mercado Pago) de quem vende: empresa, revendedor ou plataforma (ambos nulos).
 * Credenciais criptografadas, nunca devolvidas pela API nem gravadas na auditoria.
 */
class PaymentAccount extends Model
{
    use Auditable, HasUuids {
        Auditable::auditExcluded as baseAuditExcluded;
    }

    public const METHODS = ['pix' => 'Pix', 'boleto' => 'Boleto', 'card_link' => 'Link de pagamento (cartão)'];

    protected $fillable = ['tenant_id', 'reseller_id', 'provider', 'environment', 'access_token', 'public_key', 'webhook_secret', 'financial_account_id',
        'methods', 'boleto_days', 'pix_minutes', 'active', 'last_check_status', 'last_check_message', 'last_check_at'];

    protected $hidden = ['access_token', 'webhook_secret'];

    /** @return list<string> */
    protected function auditExcluded(): array
    {
        return [...$this->baseAuditExcluded(), 'access_token', 'webhook_secret'];
    }

    protected function casts(): array
    {
        return ['access_token' => 'encrypted', 'webhook_secret' => 'encrypted', 'methods' => 'array', 'active' => 'boolean',
            'boleto_days' => 'integer', 'pix_minutes' => 'integer', 'last_check_at' => 'datetime'];
    }

    public function hasToken(): bool
    {
        return $this->getRawOriginal('access_token') !== null;
    }
}
