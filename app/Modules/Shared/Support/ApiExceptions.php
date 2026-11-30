<?php

namespace App\Modules\Shared\Support;

use App\Modules\Identity\Exceptions\AuthFailure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** Tratamento global de erros: toda falha em /api/* sai no envelope padrão. */
class ApiExceptions
{
    public static function register(Exceptions $exceptions): void
    {
        $exceptions->dontReport([AuthFailure::class]);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request, Throwable $e) => self::wants($request) || $request->expectsJson()
        );

        $exceptions->render(function (ValidationException $e, Request $request) {
            return self::wants($request)
                ? ApiResponse::error('VALIDATION_ERROR', 'Dados inválidos.', 422, $e->errors())
                : null;
        });

        $exceptions->render(function (AuthenticationException $e, Request $request) {
            return self::wants($request)
                ? ApiResponse::error('UNAUTHENTICATED', 'Autenticação necessária.', 401)
                : null;
        });

        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            if (! self::wants($request)) {
                return null;
            }
            $status = $e->getStatusCode();
            [$code, $message] = match ($status) {
                400 => ['BAD_REQUEST', 'Requisição inválida.'],
                401 => ['UNAUTHENTICATED', 'Autenticação necessária.'],
                403 => ['FORBIDDEN', 'Você não tem permissão para esta ação.'],
                404 => ['NOT_FOUND', 'Recurso não encontrado.'],
                405 => ['METHOD_NOT_ALLOWED', 'Método não permitido.'],
                419 => ['CSRF_MISMATCH', 'Sessão expirada ou token CSRF inválido.'],
                429 => ['TOO_MANY_REQUESTS', 'Muitas requisições. Tente novamente em instantes.'],
                default => ['HTTP_ERROR', 'Erro na requisição.'],
            };
            if (in_array($status, [403, 429], true)) {
                SecurityLog::warning('http.'.$status, ['method' => $request->method(), 'path' => $request->path()]);
            }
            $response = ApiResponse::error($code, $message, $status);
            foreach ($e->getHeaders() as $name => $value) {
                $response->headers->set($name, $value);
            }

            return $response;
        });

        $exceptions->render(function (Throwable $e, Request $request) {
            if (! self::wants($request) || $e instanceof HttpResponseException) {
                return null;
            }
            $debug = (bool) config('app.debug');

            return ApiResponse::error(
                'INTERNAL_ERROR',
                $debug ? $e->getMessage() : 'Erro interno do servidor.',
                500,
                $debug ? ['exception' => class_basename($e)] : []
            );
        });
    }

    private static function wants(Request $request): bool
    {
        return $request->is('api/*');
    }
}
