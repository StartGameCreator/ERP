<?php

namespace App\Modules\Tenants\Scopes;

use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/** Tabela de empresas: o usuário de empresa vê só a sua; o revendedor, as dele. */
class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $context = app(TenantContext::class);
        if (! $context->isEnforced() || $context->isPlatform()) {
            return;
        }

        if ($context->tenantId() !== null) {
            $builder->where($model->qualifyColumn('id'), $context->tenantId());
        } elseif ($context->resellerId() !== null) {
            $builder->where($model->qualifyColumn('reseller_id'), $context->resellerId());
        } else {
            $builder->whereRaw('1 = 0');
        }
    }
}
