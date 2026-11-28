<?php

namespace App\Modules\Billing\Http\Concerns;

use App\Modules\Billing\Models\Subscription;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * Quem vende no contexto atual: a plataforma (vende a revendedores; seller = null)
 * ou um revendedor (vende às suas empresas; seller = id do revendedor). Empresa não vende.
 */
trait ActsAsSeller
{
    abstract protected function context(): TenantContext;

    protected function ensureSeller(): void
    {
        abort_if($this->context()->tenantId() !== null || (! $this->context()->isPlatform() && $this->context()->resellerId() === null), 403);
    }

    protected function sellerId(): ?string
    {
        return $this->context()->isPlatform() ? null : $this->context()->resellerId();
    }

    /** Assinaturas/faturas vendidas por este vendedor (o revendedor nunca mexe nas próprias). */
    protected function sold(Builder $query, bool $platformIncludesTenants = false): Builder
    {
        if ($this->context()->isPlatform()) {
            return $platformIncludesTenants ? $query : $query->whereNull($query->qualifyColumn('tenant_id'));
        }

        return $query->where($query->qualifyColumn('reseller_id'), $this->context()->resellerId())->whereNotNull($query->qualifyColumn('tenant_id'));
    }

    protected function soldSubscription(string $id): Subscription
    {
        return $this->sold(Subscription::query(), true)->findOrFail($id);
    }
}
