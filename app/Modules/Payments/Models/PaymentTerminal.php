<?php

namespace App\Modules\Payments\Models;

use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Maquininha Mercado Pago Point ligada a uma filial (o PDV da filial manda a cobrança para ela). */
class PaymentTerminal extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = ['tenant_id', 'branch_id', 'account_id', 'device_id', 'name', 'active'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }
}
