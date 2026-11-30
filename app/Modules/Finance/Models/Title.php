<?php

namespace App\Modules\Finance\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Modules\MasterData\Models\Person;
use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Título a receber (receivable) ou a pagar (payable). Em aberto = valor − pago − abatido. */
class Title extends Model
{
    use Auditable, BelongsToTenant, HasUuids;

    protected $fillable = ['tenant_id', 'branch_id', 'kind', 'number', 'person_id', 'category_id', 'description', 'document_type', 'document_id', 'installment', 'installments', 'issue_date', 'due_date', 'amount_cents', 'paid_cents', 'deducted_cents', 'interest_cents', 'fine_cents', 'discount_cents', 'status', 'notes', 'canceled_at'];

    protected function casts(): array
    {
        return ['number' => 'integer', 'installment' => 'integer', 'installments' => 'integer', 'issue_date' => 'date', 'due_date' => 'date', 'amount_cents' => 'integer', 'paid_cents' => 'integer', 'deducted_cents' => 'integer', 'interest_cents' => 'integer', 'fine_cents' => 'integer', 'discount_cents' => 'integer', 'canceled_at' => 'datetime'];
    }

    public function openCents(): int
    {
        return max(0, $this->amount_cents - $this->paid_cents - $this->deducted_cents);
    }

    public function isOverdue(): bool
    {
        return in_array($this->status, ['open', 'partial'], true) && $this->due_date->lt(now()->startOfDay());
    }

    /** Recalcula a situação pelo que falta quitar. */
    public function refreshStatus(): void
    {
        if ($this->status === 'canceled') {
            return;
        }
        $this->status = $this->openCents() === 0 ? 'paid' : ($this->paid_cents > 0 || $this->deducted_cents > 0 ? 'partial' : 'open');
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class)->withTrashed();
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(FinancialCategory::class);
    }

    public function settlements(): HasMany
    {
        return $this->hasMany(Settlement::class);
    }
}
