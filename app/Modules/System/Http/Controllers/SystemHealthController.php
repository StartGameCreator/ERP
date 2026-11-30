<?php

namespace App\Modules\System\Http\Controllers;

use App\Modules\Audit\Services\AuditService;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\System\Services\DockerMonitor;
use App\Modules\System\Services\HealthReport;
use App\Modules\System\Services\LogReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Saúde do sistema: VPS, serviços, containers, projeto e logs.
 * Dados de infraestrutura atravessam todos os tenants: só o administrador da plataforma acessa.
 */
class SystemHealthController
{
    public function show(Request $request, HealthReport $report): JsonResponse
    {
        $this->authorize($request);

        return ApiResponse::success($report->build($request->boolean('fresh')));
    }

    public function logs(Request $request, LogReader $reader): JsonResponse
    {
        $this->authorize($request);
        $data = $request->validate([
            'level' => ['nullable', Rule::in(LogReader::LEVELS)],
            'search' => ['nullable', 'string', 'max:200'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);

        return ApiResponse::success($reader->read($data));
    }

    public function containerLogs(Request $request, DockerMonitor $docker, string $id): JsonResponse
    {
        $this->authorize($request);
        $data = $request->validate(['tail' => ['nullable', 'integer', 'min:10', 'max:2000']]);

        try {
            $lines = $docker->logs($id, (int) ($data['tail'] ?? config('system_monitor.logs.container_tail', 300)));
        } catch (Throwable) {
            return ApiResponse::error('DOCKER_UNAVAILABLE', 'Não foi possível ler os logs do container.', 503);
        }
        if ($lines === null) {
            throw new NotFoundHttpException('Container não encontrado.');
        }

        AuditService::record('system.container_logs.viewed', metadata: ['container' => $id, 'lines' => count($lines)]);

        return ApiResponse::success(['container' => $id, 'lines' => $lines]);
    }

    private function authorize(Request $request): void
    {
        if (! $request->user()?->is_platform_admin) {
            throw new AccessDeniedHttpException('Somente o administrador da plataforma pode ver a saúde do sistema.');
        }
    }
}
