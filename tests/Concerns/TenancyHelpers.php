<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;

/** Cenários de multi-tenancy: usuários de empresa, de revendedor e da plataforma. */
trait TenancyHelpers
{
    use FoundationHelpers;

    /** @param  array<int,string>  $permissions */
    protected function tenantUser(Tenant $tenant, array $permissions = []): User
    {
        return $this->grant(User::factory()->forTenant($tenant)->create(), $permissions);
    }

    /** @param  array<int,string>  $permissions */
    protected function resellerUser(Reseller $reseller, array $permissions = []): User
    {
        return $this->grant(User::factory()->forReseller($reseller)->create(), $permissions);
    }

    protected function platformAdmin(): User
    {
        return User::factory()->platformAdmin()->create();
    }
}
