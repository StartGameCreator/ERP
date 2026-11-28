<?php

namespace App\Modules\Billing\Scopes;

use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/** Planos: o revendedor vê os da plataforma e os próprios; a empresa, os do seu revendedor. */
class PlanScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $context = app(TenantContext::class);
        if (! $context->isEnforced() || $context->isPlatform()) {
            return;
        }

        $column = $model->qualifyColumn('reseller_id');
        if ($context->tenantId() !== null) {
            $builder->where($column, $context->resellerId());
        } elseif ($context->resellerId() !== null) {
            $builder->where(fn (Builder $q) => $q->where($column, $context->resellerId())->orWhereNull($column));
        } else {
            $builder->whereRaw('1 = 0');
        }
    }
}
