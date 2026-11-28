<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Identity\Notifications\UserInvitation;
use App\Modules\Identity\Services\RoleAssignment;
use App\Modules\Identity\Services\SessionRegistry;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Usuários de empresas e de revendedores. A tabela users não tem RLS (o login precisa dela antes
 * do contexto), então o escopo é aplicado aqui, sempre por visibleUsers().
 * Administradores da plataforma não são criados nem alterados por esta API.
 */
class UserController
{
    public function __construct(private TenantContext $context, private RoleAssignment $roles, private SessionRegistry $sessions) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['active', 'suspended', 'invited'])],
            'tenant_id' => ['nullable', 'uuid'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = $this->visibleUsers()
            ->with('roles:id,name')
            ->when($data['q'] ?? null, function (Builder $query, string $term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $query->where(fn (Builder $q) => $q->where('name', 'ilike', $like)->orWhere('email', 'ilike', $like));
            })
            ->when($data['status'] ?? null, fn (Builder $q, string $status) => $q->where('status', $status))
            ->when($data['tenant_id'] ?? null, fn (Builder $q, string $id) => $q->where('tenant_id', $id))
            ->orderBy('name')
            ->paginate($data['per_page'] ?? 25);

        return ApiResponse::paginated($page, $page->getCollection()->map(self::present(...))->all());
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success(self::present($this->visibleUsers()->with('roles:id,name')->findOrFail($id)));
    }

    /** Convida um usuário: ele recebe um e-mail para criar a senha (status "invited" até aceitar). */
    public function store(Request $request): JsonResponse
    {
        // O e-mail é gravado em minúsculas: a checagem de duplicidade precisa comparar igual.
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
            'tenant_id' => ['nullable', 'uuid'],
            'reseller_id' => ['nullable', 'uuid'],
            'role_ids' => ['present', 'array'],
            'role_ids.*' => ['uuid'],
        ]);
        $actor = $request->user();
        [$tenantId, $resellerId] = $this->placement($data);

        $user = DB::transaction(function () use ($data, $actor, $tenantId, $resellerId) {
            $user = new User(['name' => $data['name'], 'email' => $data['email'], 'tenant_id' => $tenantId, 'reseller_id' => $resellerId]);
            $user->password = Str::password(40);
            $user->status = 'invited';
            $roles = $this->roles->assignable($actor, $user, $data['role_ids']);
            $user->save();
            $user->roles()->sync($roles->pluck('id'));

            return $user;
        });

        $this->sendInvitation($user, $actor);

        return ApiResponse::success(self::present($user->load('roles:id,name')), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $user = $this->visibleUsers()->findOrFail($id);
        $actor = $request->user();
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'status' => ['sometimes', 'required', Rule::in(['active', 'suspended'])],
            'role_ids' => ['sometimes', 'array'],
            'role_ids.*' => ['uuid'],
        ]);

        if ($user->is($actor) && (isset($data['status']) || isset($data['role_ids']))) {
            throw ValidationException::withMessages(['status' => 'Você não pode alterar a própria situação nem os próprios papéis.']);
        }
        if (isset($data['status']) && $user->status === 'invited') {
            throw ValidationException::withMessages(['status' => 'O convite ainda não foi aceito.']);
        }

        DB::transaction(function () use ($user, $actor, $data) {
            if (isset($data['role_ids'])) {
                // Não pode remover papéis com permissões que o próprio usuário atual não tem.
                $this->roles->ensureGrantable($actor, $user->roles()->with('permissions')->get()->flatMap(fn ($r) => $r->permissions->pluck('code'))->unique()->all());
                $roles = $this->roles->assignable($actor, $user, $data['role_ids']);
                $user->roles()->sync($roles->pluck('id'));
                $user->flushPermissionCache();
                AuditService::record('user.roles_changed', $user, [], ['role_ids' => $roles->pluck('id')->all()]);
            }
            $user->fill(array_intersect_key($data, array_flip(['name', 'status'])))->save();
        });

        if (($data['status'] ?? null) === 'suspended') {
            $user->tokens()->delete();
            $this->sessions->revokeAll($user);
        }

        return ApiResponse::success(self::present($user->load('roles:id,name')));
    }

    public function resendInvitation(Request $request, string $id): JsonResponse
    {
        $user = $this->visibleUsers()->findOrFail($id);
        if ($user->status !== 'invited') {
            throw ValidationException::withMessages(['status' => 'Este usuário já aceitou o convite.']);
        }
        $this->sendInvitation($user, $request->user());

        return ApiResponse::success(['message' => 'Convite reenviado.']);
    }

    private function visibleUsers(): Builder
    {
        $query = User::query()->where('is_platform_admin', false);

        if ($this->context->isPlatform()) {
            return $query;
        }
        if ($this->context->tenantId() !== null) {
            return $query->where('tenant_id', $this->context->tenantId());
        }
        if ($this->context->resellerId() !== null) {
            return $query->where('reseller_id', $this->context->resellerId());
        }

        return $query->whereRaw('1 = 0');
    }

    /**
     * Onde o novo usuário fica: empresa (tenant_id) ou revendedor (reseller_id, sem empresa).
     *
     * @param  array<string,mixed>  $data
     * @return array{0: ?string, 1: ?string}
     */
    private function placement(array $data): array
    {
        if ($this->context->tenantId() !== null) {
            return [$this->context->tenantId(), $this->context->resellerId()];
        }

        if (! empty($data['tenant_id'])) {
            $tenant = Tenant::query()->find($data['tenant_id']); // escopo: só empresas visíveis
            if ($tenant === null) {
                throw ValidationException::withMessages(['tenant_id' => 'Empresa não encontrada.']);
            }

            return [$tenant->id, $tenant->reseller_id];
        }

        $resellerId = $this->context->isPlatform() ? ($data['reseller_id'] ?? null) : $this->context->resellerId();
        if ($resellerId === null || Reseller::query()->find($resellerId) === null) {
            throw ValidationException::withMessages(['tenant_id' => 'Informe a empresa ou o revendedor do usuário.']);
        }

        return [null, $resellerId];
    }

    private function sendInvitation(User $user, User $actor): void
    {
        $token = Password::broker('invitations')->createToken($user);
        $user->notify(new UserInvitation($token, $actor->name));
        AuditService::record('user.invited', $user, [], [], ['invited_by' => $actor->id]);
    }

    /** @return array<string,mixed> */
    public static function present(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'status' => $user->status,
            'tenant_id' => $user->tenant_id,
            'reseller_id' => $user->reseller_id,
            'mfa_enabled' => $user->hasMfa(),
            'last_login_at' => $user->last_login_at?->toIso8601String(),
            'roles' => $user->roles->map(fn ($r) => ['id' => $r->id, 'name' => $r->name])->values()->all(),
        ];
    }
}
