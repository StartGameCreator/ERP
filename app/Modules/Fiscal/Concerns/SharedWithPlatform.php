<?php

namespace App\Modules\Fiscal\Concerns;

use App\Modules\Tenants\Models\Tenant;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Registro da plataforma (tenant_id nulo, visível a todas as empresas) ou de uma empresa.
 * Empresa vê os da plataforma + os seus; revendedor vê os da plataforma + os das suas empresas; plataforma vê tudo.
 * Ao criar, a empresa do contexto é gravada; a plataforma grava registros compartilhados.
 */
trait SharedWithPlatform
{
    public static function bootSharedWithPlatform(): void
    {
        static::addGlobalScope('shared_with_platform', function (Builder $builder) {
            $context = app(TenantContext::class);
            if (! $context->isEnforced() || $context->isPlatform()) {
                return;
            }
            $column = $builder->getModel()->qualifyColumn('tenant_id');
            $builder->where(function (Builder $q) use ($context, $column) {
                $q->whereNull($column);
                if ($context->tenantId() !== null) {
                    $q->orWhere($column, $context->tenantId());
                } elseif ($context->resellerId() !== null) {
                    $q->orWhereIn($column, Tenant::withoutGlobalScopes()->where('reseller_id', $context->resellerId())->select('id'));
                }
            });
        });

        static::creating(function (Model $model) {
            $tenantId = app(TenantContext::class)->tenantId();
            if ($model->getAttribute('tenant_id') === null && $tenantId !== null) {
                $model->setAttribute('tenant_id', $tenantId);
            }
        });
    }

    public function isPlatformShared(): bool
    {
        return $this->getAttribute('tenant_id') === null;
    }
}
