<?php

namespace App\Modules\Finance\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Conta financeira (banco, caixa ou carteira digital). Saldo = saldo inicial + lançamentos. */
class FinancialAccount extends Model
{
    use Auditable, BelongsToTenant, HasUuids;

    protected $fillable = ['tenant_id', 'branch_id', 'type', 'name', 'bank_code', 'agency', 'number', 'opening_balance_cents', 'opening_date', 'active'];

    protected function casts(): array
    {
        return ['opening_balance_cents' => 'integer', 'opening_date' => 'date', 'active' => 'boolean'];
    }

    public function entries(): HasMany
    {
        return $this->hasMany(FinancialEntry::class, 'account_id');
    }

    /** Saldo em centavos (até a data informada, inclusive). */
    public function balance(?string $until = null): int
    {
        $sum = FinancialEntry::withoutGlobalScopes()->where('account_id', $this->id)
            ->when($until, fn ($q) => $q->where('entry_date', '<=', $until))
            ->selectRaw("coalesce(sum(case when direction = 'in' then amount_cents else -amount_cents end), 0) as s")->value('s');

        return $this->opening_balance_cents + (int) $sum;
    }
}
