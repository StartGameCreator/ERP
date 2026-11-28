<?php

namespace App\Modules\MasterData\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Condição de pagamento: dias de cada parcela a partir da venda. */
class PaymentTerm extends Model
{
    use Auditable, BelongsToTenant, HasUuids;

    protected $fillable = ['tenant_id', 'name', 'installments', 'active'];

    protected function casts(): array
    {
        return ['installments' => 'array', 'active' => 'boolean'];
    }
}
