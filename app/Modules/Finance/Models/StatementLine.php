<?php

namespace App\Modules\Finance\Models;

use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Linha do extrato: pareada com um lançamento, ignorada ou pendente. */
class StatementLine extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = ['tenant_id', 'statement_import_id', 'account_id', 'fitid', 'posted_at', 'amount_cents', 'memo', 'status', 'entry_id'];

    protected function casts(): array
    {
        return ['posted_at' => 'date', 'amount_cents' => 'integer'];
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(FinancialEntry::class, 'entry_id');
    }
}
