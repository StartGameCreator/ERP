<?php

namespace App\Modules\Shared\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** Uso: ->middleware('permission:audit.view') (basta ter UMA das permissões listadas). */
class RequirePermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $request->user();
        if (! $user) {
            throw new AuthenticationException();
        }
        if (! $user->hasAnyPermission($permissions)) {
            throw new AccessDeniedHttpException('Permissão insuficiente.');
        }

        return $next($request);
    }
}
