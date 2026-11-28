<?php

namespace App\Modules\Tenants\Http\Middleware;

use App\Models\User;
use App\Modules\Identity\Exceptions\AuthFailure;
use App\Modules\Shared\Support\SecurityLog;
use App\Modules\Tenants\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Monta o contexto de isolamento de cada requisição da API:
 * 1. revendedor pelo domínio (somente domínios verificados de revendedores ativos);
 * 2. empresa/revendedor do usuário autenticado, se houver;
 * 3. bloqueia conta de outro revendedor neste domínio e empresas/revendedores suspensos.
 */
class ResolveTenancy
{
    public function __construct(private TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $this->context->setDomainReseller($this->resellerForHost($request->getHost()));

            /** @var User|null $user */
            $user = Auth::guard('sanctum')->user();
            $this->context->enterRequest($user);

            if ($user !== null && ! $user->is_platform_admin) {
                $this->ensureAllowed($user, $request);
            }

            return $next($request);
        } finally {
            $this->context->reset();
        }
    }

    private function resellerForHost(string $host): ?string
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return null;
        }

        return DB::selectOne('select erp_resolve_domain(?) as id', [$host])?->id;
    }

    private function ensureAllowed(User $user, Request $request): void
    {
        $domainReseller = $this->context->domainResellerId();
        if ($domainReseller !== null && $domainReseller !== $this->context->resellerId()) {
            SecurityLog::warning('tenancy.domain_mismatch', ['user_id' => $user->id, 'host' => $request->getHost()]);
            throw new AuthFailure('DOMAIN_MISMATCH', 'Esta conta não pertence a este endereço.', 403);
        }

        $tenant = $this->context->tenant();
        $reseller = $this->context->reseller();
        $suspended = ($user->tenant_id !== null && ($tenant === null || $tenant->trashed() || $tenant->status !== 'active'))
            || ($this->context->resellerId() !== null && ($reseller === null || $reseller->trashed() || $reseller->status !== 'active'));

        if ($suspended) {
            SecurityLog::warning('tenancy.account_suspended', ['user_id' => $user->id]);
            throw new AuthFailure('ACCOUNT_SUSPENDED', 'O acesso desta empresa está suspenso. Fale com o seu revendedor.', 403);
        }
    }
}
