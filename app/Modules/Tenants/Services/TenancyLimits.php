<?php

namespace App\Modules\Tenants\Services;

use App\Models\User;
use App\Modules\Tenants\Exceptions\LimitReached;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;

/** Limites por revendedor e por empresa (null = sem limite). Registros excluídos não contam. */
class TenancyLimits
{
    public function ensureCanAddTenant(Reseller $reseller): void
    {
        $this->ensure('empresas', $reseller->max_tenants, fn () => Tenant::withoutGlobalScopes()->where('reseller_id', $reseller->id)->count());
    }

    public function ensureCanAddBranch(Tenant $tenant): void
    {
        $this->ensure('filiais', $tenant->max_branches, fn () => Branch::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count());
    }

    public function ensureCanAddUser(Tenant $tenant): void
    {
        $this->ensure('usuários', $tenant->max_users, fn () => User::query()->where('tenant_id', $tenant->id)->count());
    }

    private function ensure(string $resource, ?int $limit, callable $count): void
    {
        if ($limit !== null && $count() >= $limit) {
            throw new LimitReached($resource, $limit);
        }
    }
}
