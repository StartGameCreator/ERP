<?php

namespace App\Modules\Pos\Models;

use App\Modules\MasterData\Models\PaymentMethod;
use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Pagamento de uma venda do PDV (uma venda pode ter várias formas). */
class PosPayment extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = ['tenant_id', 'sales_order_id', 'payment_method_id', 'method_type', 'amount_cents', 'change_cents', 'cash_session_id', 'title_id', 'charge_id'];

    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'change_cents' => 'integer'];
    }

    public function method(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class, 'payment_method_id');
    }
}
