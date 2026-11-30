<?php

namespace App\Modules\System\Services;

use Illuminate\Database\Migrations\Migrator;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Junta VPS, serviços, containers e projeto num único relatório com o estado geral. */
class HealthReport
{
    public function __construct(
        private HostMetrics $host,
        private ServiceChecks $services,
        private DockerMonitor $docker,
        private LogReader $logs,
    ) {}

    public function build(bool $fresh = false): array
    {
        $ttl = (int) config('system_monitor.cache_seconds', 5);
        if ($fresh || $ttl <= 0) {
            return $this->collect();
        }

        // Cache em array/arquivo local: evita coletas paralelas com várias abas abertas.
        return Cache::remember('system-monitor:report', $ttl, fn () => $this->collect());
    }

    public function collect(): array
    {
        $host = $this->host->collect();
        $host = $this->withHostStatus($host);
        $services = $this->services->all();
        $containers = $this->docker->collect();
        $project = $this->project();

        $logCounts = $this->logs->read(['limit' => 1])['counts'];

        return [
            'status' => $this->overall($host, $services, $containers, $project),
            'collected_at' => now()->toIso8601String(),
            'host' => $host,
            'services' => $services,
            'containers' => $containers,
            'project' => $project,
            'logs' => [
                'errors' => array_sum(array_intersect_key($logCounts, array_flip(['error', 'critical', 'alert', 'emergency']))),
                'warnings' => $logCounts['warning'] ?? 0,
            ],
        ];
    }

    private function withHostStatus(array $host): array
    {
        if (! ($host['available'] ?? false)) {
            return $host;
        }
        $t = config('system_monitor.thresholds');
        foreach (['cpu' => 'cpu', 'memory' => 'memory', 'disk' => 'disk'] as $key => $limit) {
            if (isset($host[$key])) {
                $host[$key]['status'] = self::level($host[$key]['percent'] ?? null, $t[$limit] ?? []);
            }
        }

        return $host;
    }

    /** operational | degraded | down a partir de um percentual e limites. */
    public static function level(?float $percent, array $limits): string
    {
        if ($percent === null) {
            return 'unknown';
        }

        return match (true) {
            $percent >= ($limits['critical'] ?? 95) => 'down',
            $percent >= ($limits['warning'] ?? 80) => 'degraded',
            default => 'operational',
        };
    }

    private function overall(array $host, array $services, array $containers, array $project): array
    {
        $issues = [];

        if ($project['environment'] === 'production' && $project['debug']) {
            $issues[] = ['severity' => 'degraded', 'message' => 'APP_DEBUG ligado em produção (expõe detalhes internos)'];
        }
        if (($project['migrations']['pending'] ?? 0) > 0) {
            $issues[] = ['severity' => 'degraded', 'message' => $project['migrations']['pending'].' migração(ões) pendente(s)'];
        }
        if ($project['maintenance']) {
            $issues[] = ['severity' => 'degraded', 'message' => 'Aplicação em modo de manutenção'];
        }

        foreach (['cpu' => 'CPU', 'memory' => 'Memória', 'disk' => 'Disco'] as $key => $label) {
            $status = $host[$key]['status'] ?? null;
            if (in_array($status, ['degraded', 'down'], true)) {
                $issues[] = ['severity' => $status, 'message' => "{$label} em ".str_replace('.', ',', (string) $host[$key]['percent']).'%'];
            }
        }
        foreach ($services as $s) {
            if (in_array($s['status'], ['degraded', 'down'], true)) {
                $issues[] = ['severity' => $s['status'], 'message' => "{$s['name']}: {$s['message']}"];
            }
        }
        if ($containers['available'] ?? false) {
            foreach ($containers['items'] as $c) {
                if ($c['health'] === 'unhealthy' || in_array($c['state'], ['restarting', 'dead'], true)) {
                    $issues[] = ['severity' => 'down', 'message' => "Container {$c['name']}: {$c['status']}"];
                } elseif (! $c['running']) {
                    $issues[] = ['severity' => 'degraded', 'message' => "Container {$c['name']} parado ({$c['status']})"];
                }
            }
        }

        $severities = array_column($issues, 'severity');
        $level = in_array('down', $severities, true) ? 'down' : ($severities ? 'degraded' : 'operational');

        return ['level' => $level, 'issues' => $issues];
    }

    private function project(): array
    {
        $migrations = null;
        try {
            /** @var Migrator $migrator */
            $migrator = app('migrator');
            if ($migrator->repositoryExists()) {
                $files = $migrator->getMigrationFiles(array_merge([database_path('migrations')], $migrator->paths()));
                $ran = $migrator->getRepository()->getRan();
                $migrations = ['applied' => count($ran), 'pending' => count(array_diff(array_keys($files), $ran))];
            }
        } catch (Throwable) {
            $migrations = null;
        }

        $queue = (string) config('queue.default');

        return [
            'name' => (string) config('app.name'),
            'environment' => app()->environment(),
            'debug' => (bool) config('app.debug'),
            'laravel' => Application::VERSION,
            'php' => PHP_VERSION,
            'database' => (string) config('database.default'),
            'queue' => (string) config("queue.connections.{$queue}.driver", $queue),
            'cache' => (string) config('cache.default'),
            'session' => (string) config('session.driver'),
            'timezone' => (string) config('app.timezone'),
            'url' => (string) config('app.url'),
            'opcache' => function_exists('opcache_get_status') && (bool) (@opcache_get_status(false)['opcache_enabled'] ?? false),
            'config_cached' => app()->configurationIsCached(),
            'routes_cached' => app()->routesAreCached(),
            'maintenance' => app()->isDownForMaintenance(),
            'migrations' => $migrations,
            'php_memory_limit' => ini_get('memory_limit') ?: null,
            'extensions' => array_values(array_intersect(
                ['pdo_pgsql', 'pdo_mysql', 'redis', 'opcache', 'intl', 'gd', 'bcmath', 'pcntl', 'sodium', 'zip'],
                array_map('strtolower', get_loaded_extensions())
            )),
        ];
    }
}
