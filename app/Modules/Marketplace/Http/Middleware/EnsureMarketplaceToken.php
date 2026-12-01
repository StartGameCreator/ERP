<?php

namespace App\Modules\Marketplace\Http\Middleware;

use App\Modules\Marketplace\Models\MarketplaceLink;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * API de integração: só o token técnico emitido no provisionamento (habilidade "marketplace"),
 * do usuário de integração de uma empresa com vínculo ativo. Tokens de pessoas não entram aqui.
 */
class EnsureMarketplaceToken
{
    public const ABILITY = 'marketplace';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();

        if (! $token instanceof PersonalAccessToken || ! $token->can(self::ABILITY) || $user->tenant_id === null) {
            throw new AccessDeniedHttpException('Token sem acesso à integração do marketplace.');
        }

        $link = MarketplaceLink::query()->where('integration_user_id', $user->id)->where('active', true)->first();
        if ($link === null) {
            throw new AccessDeniedHttpException('Integração com o marketplace desativada para esta empresa.');
        }
        $request->attributes->set('marketplace_link', $link);

        return $next($request);
    }
}
