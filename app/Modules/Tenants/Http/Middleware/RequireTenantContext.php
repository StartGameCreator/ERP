<?php

namespace App\Modules\Tenants\Http\Middleware;

use App\Modules\Identity\Exceptions\AuthFailure;
use App\Modules\Tenants\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Uso: ->middleware('tenant'). Rotas de dados de uma empresa (cadastros, estoque…) exigem usuário de empresa. */
class RequireTenantContext
{
    public function __construct(private TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->context->tenantId() === null) {
            throw new AuthFailure('TENANT_REQUIRED', 'Esta área é de uma empresa. Entre com um usuário da empresa.', 403);
        }

        return $next($request);
    }
}
