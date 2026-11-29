<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Modules\Payments\Services\WebhookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Endpoint público dos avisos de pagamento: guarda e enfileira; nada é aplicado sem conferir a assinatura. */
class WebhookController
{
    public function __invoke(Request $request, string $provider, string $account, WebhookService $webhooks): JsonResponse
    {
        abort_unless($provider === 'mercadopago', 404);
        // Mantém o nome "data.id" (o PHP troca o ponto por "_" em $_GET).
        $query = [];
        foreach (explode('&', (string) $request->getQueryString()) as $pair) {
            if ($pair !== '') {
                [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
                $query[urldecode($k)] = urldecode($v);
            }
        }
        $headers = array_map(fn ($v) => (string) ($v[0] ?? ''), array_intersect_key($request->headers->all(), array_flip(['x-signature', 'x-request-id', 'content-type', 'user-agent'])));
        $webhooks->receive($provider, $account, $headers, $query, $request->getContent());

        return response()->json(['ok' => true]);
    }
}
