<?php

namespace App\Modules\Identity\Services;

use App\Models\User;
use App\Modules\Identity\Models\Permission;
use App\Modules\Identity\Models\Role;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Regras de papéis (contra escalonamento de privilégio):
 * - um papel só serve ao nível do usuário: empresa (scope tenant) ou revendedor (scope reseller);
 * - papéis personalizados pertencem a uma empresa ou a um revendedor e só valem ali;
 * - quem não é da plataforma só concede permissões que ele mesmo tem;
 * - o papel de administrador da plataforma nunca é atribuído pela API.
 */
class RoleAssignment
{
    /** Papéis técnicos (usuários de integração): não aparecem nem podem ser dados a pessoas. */
    public const TECHNICAL_ROLES = ['marketplace_integration'];

    public function __construct(private TenantContext $context) {}

    /** Papéis que o usuário atual pode ver e gerenciar. */
    public function visibleRoles(): Builder
    {
        $query = Role::query()->where('scope', '!=', 'platform')->whereNotIn('slug', self::TECHNICAL_ROLES);
        if ($this->context->isPlatform()) {
            return $query;
        }

        return $query->where(function (Builder $q) {
            $q->where(fn (Builder $s) => $s->where('is_system', true)->whereIn('scope', $this->scopesForActor()));
            if ($this->context->tenantId() !== null) {
                $q->orWhere('tenant_id', $this->context->tenantId());
            } elseif ($this->context->resellerId() !== null) {
                $q->orWhere(fn (Builder $s) => $s->where('reseller_id', $this->context->resellerId())->whereNull('tenant_id'));
            }
        });
    }

    /**
     * Valida e devolve os papéis a atribuir ao usuário alvo.
     *
     * @param  array<int,string>  $roleIds
     * @return Collection<int,Role>
     */
    public function assignable(User $actor, User $target, array $roleIds): Collection
    {
        $roles = Role::query()->with('permissions')->whereIn('id', $roleIds)->get();
        $scope = $target->tenant_id !== null ? 'tenant' : 'reseller';

        foreach ($roles as $role) {
            $ownedElsewhere = $role->tenant_id !== null ? $role->tenant_id !== $target->tenant_id
                : ($role->reseller_id !== null && $role->reseller_id !== $target->reseller_id);
            if ($role->scope !== $scope || $ownedElsewhere || in_array($role->slug, self::TECHNICAL_ROLES, true)
                || (! $role->is_system && $role->tenant_id === null && $role->reseller_id === null)) {
                throw ValidationException::withMessages(['role_ids' => "O papel \"{$role->name}\" não pode ser atribuído a este usuário."]);
            }
        }
        if ($roles->count() !== count(array_unique($roleIds))) {
            throw ValidationException::withMessages(['role_ids' => 'Papel não encontrado.']);
        }

        $this->ensureGrantable($actor, $roles->flatMap(fn (Role $r) => $r->permissions->pluck('code'))->unique()->all());

        return $roles;
    }

    /** @param  array<int,string>  $codes */
    public function ensureGrantable(User $actor, array $codes): void
    {
        if ($actor->is_platform_admin) {
            return;
        }
        $missing = array_diff($codes, $actor->permissionCodes()->all());
        if ($missing !== []) {
            throw ValidationException::withMessages(['role_ids' => 'Você não pode conceder permissões que não possui: '.implode(', ', $missing).'.']);
        }
    }

    /** Permissões que o usuário atual pode usar em papéis personalizados. */
    public function grantablePermissions(User $actor): Builder
    {
        $query = Permission::query()->where('module', '!=', 'platform')->orderBy('module')->orderBy('code');

        return $actor->is_platform_admin ? $query : $query->whereIn('code', $actor->permissionCodes()->all());
    }

    /** @return array<int,string> */
    private function scopesForActor(): array
    {
        return $this->context->tenantId() !== null ? ['tenant'] : ['tenant', 'reseller'];
    }
}
