<?php

namespace App\Modules\Finance\Models;

use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lançamento numa conta (entrada/saída). Não se apaga: estorno é outro lançamento. */
class FinancialEntry extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = ['tenant_id', 'account_id', 'direction', 'amount_cents', 'entry_date', 'category_id', 'title_id', 'cash_session_id', 'transfer_id', 'reverses_entry_id', 'origin', 'description', 'reconciled_at', 'user_id'];

    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'entry_date' => 'date', 'reconciled_at' => 'datetime'];
    }

    public function signedCents(): int
    {
        return $this->direction === 'in' ? $this->amount_cents : -$this->amount_cents;
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class, 'account_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(FinancialCategory::class);
    }

    public function title(): BelongsTo
    {
        return $this->belongsTo(Title::class);
    }
}
