<?php

namespace App\Modules\Payments\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Cobrança gerada no provedor (Pix, boleto ou link de cartão) para um título a receber ou uma fatura da plataforma. */
class PaymentCharge extends Model
{
    use HasUuids;

    public const STATUSES = ['pending' => 'Aguardando pagamento', 'paid' => 'Paga', 'canceled' => 'Cancelada', 'expired' => 'Vencida', 'failed' => 'Recusada', 'refunded' => 'Estornada'];

    protected $fillable = ['tenant_id', 'reseller_id', 'account_id', 'payable_type', 'payable_id', 'customer_tenant_id', 'customer_reseller_id', 'method', 'amount_cents',
        'status', 'provider_id', 'provider_status', 'pix_code', 'pix_qr_base64', 'boleto_url', 'boleto_barcode', 'checkout_url', 'expires_at', 'paid_at', 'paid_cents',
        'fee_cents', 'settlement_id', 'error', 'next_check_at', 'user_id'];

    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'paid_cents' => 'integer', 'fee_cents' => 'integer', 'expires_at' => 'datetime', 'paid_at' => 'datetime', 'next_check_at' => 'datetime'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(PaymentAccount::class, 'account_id');
    }
}
