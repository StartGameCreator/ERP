<?php

namespace App\Modules\Billing\Http\Middleware;

use App\Modules\Tenants\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Uso: ->middleware('module:food'). Bloqueia rotas de módulos não liberados pelo plano.
 * Empresa: módulos da empresa; revendedor: módulos do revendedor; plataforma: todos.
 */
class RequireModule
{
    public function __construct(private TenantContext $context) {}

    public function handle(Request $request, Closure $next, string $module): Response
    {
        if (! $this->context->isPlatform()) {
            $modules = ($this->context->tenantId() !== null ? $this->context->tenant()?->modules : $this->context->reseller()?->modules) ?? [];
            if (! in_array($module, $modules, true)) {
                abort(403, 'Módulo não incluído no seu plano.');
            }
        }

        return $next($request);
    }
}
