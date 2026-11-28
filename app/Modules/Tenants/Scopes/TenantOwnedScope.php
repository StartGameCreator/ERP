<?php

namespace App\Modules\Tenants\Scopes;

use App\Modules\Tenants\Models\Tenant;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/** Registros que pertencem a uma empresa (coluna tenant_id). */
class TenantOwnedScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $context = app(TenantContext::class);
        if (! $context->isEnforced() || $context->isPlatform()) {
            return;
        }

        $column = $model->qualifyColumn('tenant_id');

        if ($context->tenantId() !== null) {
            $builder->where($column, $context->tenantId());
        } elseif ($context->resellerId() !== null) {
            $builder->whereIn($column, Tenant::withoutGlobalScopes()->where('reseller_id', $context->resellerId())->select('id'));
        } else {
            $builder->whereRaw('1 = 0');
        }
    }
}
