<?php

namespace App\Modules\Finance\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Sessão de caixa (abertura → fechamento) de uma conta do tipo caixa. */
class CashSession extends Model
{
    use Auditable, BelongsToTenant, HasUuids;

    protected $fillable = ['tenant_id', 'account_id', 'status', 'opening_balance_cents', 'opened_by', 'opened_at', 'expected_cents', 'counted_cents', 'difference_cents', 'closed_by', 'closed_at', 'notes'];

    protected function casts(): array
    {
        return ['opening_balance_cents' => 'integer', 'expected_cents' => 'integer', 'counted_cents' => 'integer', 'difference_cents' => 'integer', 'opened_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class, 'account_id');
    }
}
