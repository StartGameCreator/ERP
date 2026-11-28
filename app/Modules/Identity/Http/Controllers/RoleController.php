<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Models\Permission;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Services\RoleAssignment;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Papéis. Os de sistema (semeados) são só leitura; a empresa e o revendedor criam papéis próprios
 * apenas com permissões que o usuário atual possui.
 */
class RoleController
{
    public function __construct(private TenantContext $context, private RoleAssignment $roles) {}

    public function index(): JsonResponse
    {
        $roles = $this->roles->visibleRoles()->with('permissions:id,code')->withCount('users')->orderByDesc('is_system')->orderBy('name')->get();

        return ApiResponse::success($roles->map(self::present(...))->all());
    }

    public function permissions(Request $request): JsonResponse
    {
        $permissions = $this->roles->grantablePermissions($request->user())->get(['code', 'module', 'description']);

        return ApiResponse::success($permissions->map(fn (Permission $p) => $p->only(['code', 'module', 'description']))->all());
    }

    public function store(Request $request): JsonResponse
    {
        abort_if($this->context->isPlatform(), 403, 'Papéis de sistema são definidos no seeder.');
        $data = $this->validated($request);

        $role = DB::transaction(function () use ($data) {
            $tenantLevel = $this->context->tenantId() !== null;
            $role = Role::create([
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'slug' => Str::slug($data['name']).'-'.Str::lower(Str::random(6)),
                'scope' => $tenantLevel ? 'tenant' : 'reseller',
                'tenant_id' => $this->context->tenantId(),
                'reseller_id' => $tenantLevel ? null : $this->context->resellerId(),
                'is_system' => false,
            ]);
            $role->permissions()->sync(Permission::whereIn('code', $data['permissions'])->pluck('id'));

            return $role;
        });

        return ApiResponse::success(self::present($role->load('permissions:id,code')->loadCount('users')), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $role = $this->editable($id);
        $data = $this->validated($request);

        DB::transaction(function () use ($role, $data) {
            $role->update(['name' => $data['name'], 'description' => $data['description'] ?? null]);
            $role->permissions()->sync(Permission::whereIn('code', $data['permissions'])->pluck('id'));
        });

        return ApiResponse::success(self::present($role->load('permissions:id,code')->loadCount('users')));
    }

    public function destroy(string $id): JsonResponse
    {
        $role = $this->editable($id);
        if ($role->users()->exists()) {
            throw ValidationException::withMessages(['role' => 'Remova o papel dos usuários antes de excluí-lo.']);
        }
        $role->delete();

        return ApiResponse::success(null);
    }

    private function editable(string $id): Role
    {
        $role = $this->roles->visibleRoles()->findOrFail($id);
        if ($role->is_system) {
            throw ValidationException::withMessages(['role' => 'Papéis de sistema não podem ser alterados.']);
        }

        return $role;
    }

    /** @return array{name: string, description?: ?string, permissions: array<int,string>} */
    private function validated(Request $request): array
    {
        $grantable = $this->roles->grantablePermissions($request->user())->pluck('code')->all();

        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:255'],
            'permissions' => ['present', 'array'],
            'permissions.*' => ['string', Rule::in($grantable)],
        ]);
    }

    /** @return array<string,mixed> */
    public static function present(Role $role): array
    {
        return [
            'id' => $role->id,
            'name' => $role->name,
            'description' => $role->description,
            'scope' => $role->scope,
            'is_system' => $role->is_system,
            'permissions' => $role->permissions->pluck('code')->values()->all(),
            'users_count' => $role->users_count ?? 0,
        ];
    }
}
