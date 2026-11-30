<?php

namespace App\Modules\Billing\Scopes;

use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Assinaturas e faturas: a empresa vê as suas; o revendedor, as próprias e as das suas empresas.
 * (Mesma regra de leitura do RLS; quem pode ALTERAR é decidido nos controllers e no RLS.)
 */
class BillingScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $context = app(TenantContext::class);
        if (! $context->isEnforced() || $context->isPlatform()) {
            return;
        }

        if ($context->tenantId() !== null) {
            $builder->where($model->qualifyColumn('tenant_id'), $context->tenantId());
        } elseif ($context->resellerId() !== null) {
            $builder->where($model->qualifyColumn('reseller_id'), $context->resellerId());
        } else {
            $builder->whereRaw('1 = 0');
        }
    }
}
