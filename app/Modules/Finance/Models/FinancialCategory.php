<?php

namespace App\Modules\Finance\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Plano de contas: categoria de receita (income) ou despesa (expense), em até dois níveis. */
class FinancialCategory extends Model
{
    use Auditable, BelongsToTenant, HasUuids;

    protected $fillable = ['tenant_id', 'parent_id', 'type', 'name', 'system_key', 'active'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }
}
