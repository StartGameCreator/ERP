<?php

namespace App\Modules\Marketplace\Http\Middleware;

use App\Modules\Shared\Support\SecurityLog;
use App\Modules\Tenants\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Provisionamento pelo marketplace: exige a chave compartilhada no cabeçalho X-Marketplace-Key.
 * Só então a requisição age como plataforma (para criar a empresa), e somente nesta rota.
 */
class VerifyProvisionKey
{
    public function __construct(private TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('marketplace.provision_key');
        $given = (string) $request->header('X-Marketplace-Key', '');

        if (strlen($expected) < 32) {
            throw new HttpException(503, 'Integração com o marketplace não configurada.');
        }
        if (! hash_equals($expected, $given)) {
            SecurityLog::warning('marketplace.provision_denied', ['ip' => $request->ip()]);
            throw new HttpException(401, 'Chave do marketplace inválida.');
        }

        $this->context->enterService();

        return $next($request);
    }
}
