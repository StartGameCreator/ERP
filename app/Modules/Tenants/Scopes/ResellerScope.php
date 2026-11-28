<?php

namespace App\Modules\Tenants\Scopes;

use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/** Tabela de revendedores: fora da plataforma, cada um vê só o próprio revendedor. */
class ResellerScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $context = app(TenantContext::class);
        if (! $context->isEnforced() || $context->isPlatform()) {
            return;
        }

        if ($context->resellerId() !== null) {
            $builder->where($model->qualifyColumn('id'), $context->resellerId());
        } else {
            $builder->whereRaw('1 = 0');
        }
    }
}
