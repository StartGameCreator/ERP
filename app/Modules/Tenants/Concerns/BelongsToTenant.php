<?php

namespace App\Modules\Tenants\Concerns;

use App\Modules\Tenants\Scopes\TenantOwnedScope;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;

/**
 * Modelo de dados de uma empresa: filtra pelo contexto e preenche tenant_id ao criar.
 * Todo modelo novo com tenant_id deve usar este trait (e ter política de RLS na sua migration).
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantOwnedScope);

        static::creating(function (Model $model) {
            $tenantId = app(TenantContext::class)->tenantId();
            if ($model->getAttribute('tenant_id') === null && $tenantId !== null) {
                $model->setAttribute('tenant_id', $tenantId);
            }
        });
    }
}
