<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\File;
use Symfony\Component\Yaml\Yaml;

class OpenApiGenerate extends Command
{
    protected $signature = 'erp:openapi {--output=docs/api/openapi.generated.yaml : caminho relativo à raiz do projeto}';

    protected $description = 'Gera a especificação OpenAPI a partir das rotas /api/v1 registradas';

    public function handle(Router $router): int
    {
        $manual = $this->manualDescriptions();
        $paths = [];

        foreach ($router->getRoutes() as $route) {
            /** @var Route $route */
            $uri = $route->uri();
            if (! str_starts_with($uri, 'api/v1/')) {
                continue;
            }
            $path = '/'.substr($uri, strlen('api/v1/'));
            $middleware = array_values(array_filter($route->gatherMiddleware(), 'is_string'));

            foreach ($route->methods() as $method) {
                if (in_array($method, ['HEAD', 'OPTIONS'], true)) {
                    continue;
                }
                $verb = strtolower($method);
                $secured = (bool) array_filter($middleware, fn ($m) => str_starts_with($m, 'auth:'));
                $permission = collect($middleware)->first(fn ($m) => str_starts_with($m, 'permission:'));
                $throttle = collect($middleware)->first(fn ($m) => str_starts_with($m, 'throttle:'));

                $operation = [
                    'tags' => [explode('/', trim($path, '/'))[0] ?: 'raiz'],
                    'summary' => $manual[$verb.' '.$path] ?? $this->summaryFromAction($route->getActionName()),
                    'operationId' => $verb.str_replace(['/', '{', '}', '-'], ['_', '', '', '_'], $path),
                    'parameters' => $this->parameters($route, $path),
                    'responses' => ['200' => ['description' => 'Sucesso', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/SuccessEnvelope']]]]],
                ];
                if ($operation['parameters'] === []) {
                    unset($operation['parameters']);
                }
                if ($secured) {
                    $operation['security'] = [['cookie' => []], ['bearer' => []]];
                    $operation['responses']['401'] = $this->errorResponse('Não autenticado');
                }
                if ($permission) {
                    $operation['x-required-permission'] = substr($permission, strlen('permission:'));
                    $operation['responses']['403'] = $this->errorResponse('Sem permissão');
                }
                if (in_array($verb, ['post', 'put', 'patch'], true)) {
                    $operation['responses']['422'] = $this->errorResponse('Dados inválidos');
                }
                if ($throttle) {
                    $operation['x-rate-limit'] = substr($throttle, strlen('throttle:'));
                    $operation['responses']['429'] = $this->errorResponse('Muitas requisições');
                }

                $paths[$path][$verb] = $operation;
            }
        }
        ksort($paths);

        $doc = [
            'openapi' => '3.0.3',
            'info' => [
                'title' => config('app.name', 'ERP White Label').' API',
                'version' => 'v1',
                'description' => 'Gerado por `php artisan erp:openapi`. Envelope padrão {success, data|error, meta}.',
            ],
            'servers' => [['url' => rtrim((string) config('app.url'), '/').'/api/v1']],
            'paths' => $paths,
            'components' => [
                'securitySchemes' => [
                    'cookie' => ['type' => 'apiKey', 'in' => 'cookie', 'name' => 'laravel_session'],
                    'bearer' => ['type' => 'http', 'scheme' => 'bearer'],
                ],
                'schemas' => [
                    'SuccessEnvelope' => ['type' => 'object', 'properties' => [
                        'success' => ['type' => 'boolean', 'example' => true],
                        'data' => ['nullable' => true],
                        'meta' => ['type' => 'object', 'properties' => ['requestId' => ['type' => 'string'], 'version' => ['type' => 'string']]],
                    ]],
                    'ErrorEnvelope' => ['type' => 'object', 'properties' => [
                        'success' => ['type' => 'boolean', 'example' => false],
                        'error' => ['type' => 'object', 'properties' => [
                            'code' => ['type' => 'string', 'example' => 'VALIDATION_ERROR'],
                            'message' => ['type' => 'string'],
                            'details' => ['type' => 'object'],
                        ]],
                        'meta' => ['type' => 'object'],
                    ]],
                ],
            ],
        ];

        $output = base_path((string) $this->option('output'));
        File::ensureDirectoryExists(dirname($output));
        File::put($output, Yaml::dump($doc, 12, 2, Yaml::DUMP_OBJECT_AS_MAP));
        $this->info('OpenAPI gerado: '.$this->option('output').' ('.count($paths).' caminhos)');

        return self::SUCCESS;
    }

    /** @return array<string,mixed> */
    private function errorResponse(string $description): array
    {
        return ['description' => $description, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/ErrorEnvelope']]]];
    }

    /** @return array<int,array<string,mixed>> */
    private function parameters(Route $route, string $path): array
    {
        preg_match_all('/\{(\w+)\??\}/', $path, $m);
        $out = [];
        foreach ($m[1] as $name) {
            $where = (string) ($route->wheres[$name] ?? '');
            $schema = str_contains($where, '[0-9a-f]') && strlen($where) > 20
                ? ['type' => 'string', 'format' => 'uuid']
                : (preg_match('/^\[?\\\\?d/', $where) ? ['type' => 'integer'] : ['type' => 'string']);
            $out[] = ['name' => $name, 'in' => 'path', 'required' => true, 'schema' => $schema];
        }

        return $out;
    }

    private function summaryFromAction(string $action): string
    {
        if (! str_contains($action, '@')) {
            return 'Closure';
        }
        [$class, $method] = explode('@', $action);

        return class_basename($class).'::'.$method;
    }

    /** @return array<string,string> resumos escritos à mão em docs/api/openapi.yaml ("verbo /caminho" => resumo) */
    private function manualDescriptions(): array
    {
        $file = base_path('docs/api/openapi.yaml');
        if (! File::exists($file)) {
            return [];
        }
        try {
            $doc = Yaml::parseFile($file);
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ((array) ($doc['paths'] ?? []) as $path => $ops) {
            foreach ((array) $ops as $verb => $op) {
                if (is_array($op) && isset($op['summary'])) {
                    $out[$verb.' '.$path] = (string) $op['summary'];
                }
            }
        }

        return $out;
    }
}
