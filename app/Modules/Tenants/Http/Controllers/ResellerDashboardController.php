<?php

namespace App\Modules\Tenants\Http\Controllers;

use App\Models\User;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Indicadores do revendedor (ou da plataforma inteira): empresas, uso dos limites e acessos recentes.
 * Empresas e filiais já vêm filtradas pelos escopos/RLS; usuários são filtrados aqui (users não tem RLS).
 */
class ResellerDashboardController
{
    /** Empresa com uso a partir deste percentual de um limite entra na lista de atenção. */
    private const NEAR_LIMIT = 0.8;

    public function __construct(private TenantContext $context) {}

    public function __invoke(Request $request): JsonResponse
    {
        abort_if($this->context->tenantId() !== null, 403);
        $data = $request->validate(['reseller_id' => ['nullable', 'uuid']]);
        $resellerId = $this->context->isPlatform() ? ($data['reseller_id'] ?? null) : $this->context->resellerId();
        $reseller = $resellerId ? Reseller::findOrFail($resellerId) : null;

        $tenants = Tenant::query()->when($resellerId, fn (Builder $q, string $id) => $q->where('reseller_id', $id));
        $tenantIds = (clone $tenants)->select('id');
        $users = User::query()->where('is_platform_admin', false)->when($resellerId, fn (Builder $q, string $id) => $q->where('reseller_id', $id));

        $byStatus = (clone $tenants)->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $userStatus = (clone $users)->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $totalTenants = (int) $byStatus->sum();

        $withUsage = (clone $tenants)
            ->where(fn (Builder $q) => $q->whereNotNull('max_users')->orWhereNotNull('max_branches'))
            ->withCount(['users', 'branches'])
            ->get()
            ->filter(fn (Tenant $t) => $this->near($t->users_count, $t->max_users) || $this->near($t->branches_count, $t->max_branches))
            ->sortBy('legal_name')
            ->values();

        $recent = (clone $users)->whereNotNull('last_login_at')->with('tenant:id,legal_name,trade_name')->orderByDesc('last_login_at')->limit(10)->get();

        return ApiResponse::success([
            'reseller' => $reseller ? ['id' => $reseller->id, 'name' => $reseller->name, 'max_tenants' => $reseller->max_tenants] : null,
            'tenants' => [
                'total' => $totalTenants,
                'active' => (int) ($byStatus['active'] ?? 0),
                'suspended' => (int) ($byStatus['suspended'] ?? 0),
                'limit' => $reseller?->max_tenants,
            ],
            'users' => [
                'total' => (int) $userStatus->sum(),
                'active' => (int) ($userStatus['active'] ?? 0),
                'invited' => (int) ($userStatus['invited'] ?? 0),
            ],
            'branches' => Branch::query()->whereIn('tenant_id', $tenantIds)->count(),
            'near_limit' => $withUsage->map(fn (Tenant $t) => [
                'id' => $t->id,
                'name' => $t->trade_name ?: $t->legal_name,
                'users' => $t->users_count,
                'max_users' => $t->max_users,
                'branches' => $t->branches_count,
                'max_branches' => $t->max_branches,
            ])->all(),
            'recent_logins' => $recent->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'tenant' => $u->tenant ? ($u->tenant->trade_name ?: $u->tenant->legal_name) : null,
                'last_login_at' => $u->last_login_at?->toIso8601String(),
            ])->all(),
        ]);
    }

    private function near(int $used, ?int $limit): bool
    {
        return $limit !== null && ($limit === 0 || $used / $limit >= self::NEAR_LIMIT);
    }
}
