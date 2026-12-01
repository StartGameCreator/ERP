<?php

use App\Modules\Billing\Http\Middleware\RequireModule;
use App\Modules\Shared\Http\Middleware\AssignRequestId;
use App\Modules\Shared\Http\Middleware\RequirePermission;
use App\Modules\Shared\Support\ApiExceptions;
use App\Modules\Tenants\Http\Middleware\RequireTenantContext;
use App\Modules\Tenants\Http\Middleware\ResolveTenancy;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        // A API não tem tela de login para redirecionar: sem sessão/token, responde 401 em JSON mesmo quando o
        // cliente não pede JSON (curl, robôs). Sem isto o Laravel procurava a rota "login" e respondia 500.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : '/login');
        // Atrás de proxy/balanceador com TLS (produção): confia nos cabeçalhos X-Forwarded-* dele para esquema, host e
        // IP — links, cookies seguros e sitemap saem em https. TRUSTED_PROXIES="*" quando a app só é acessível pelo proxy.
        if ($proxies = env('TRUSTED_PROXIES')) {
            $middleware->trustProxies(at: $proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));
        }
        $middleware->api(prepend: [AssignRequestId::class], append: [ResolveTenancy::class]);
        $middleware->alias(['permission' => RequirePermission::class, 'module' => RequireModule::class, 'tenant' => RequireTenantContext::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        ApiExceptions::register($exceptions);
    })->create();
