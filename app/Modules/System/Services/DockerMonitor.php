<?php

namespace App\Modules\System\Services;

use App\Modules\System\Support\SecretMasker;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Leitura (somente GET) da Docker Engine API: containers, consumo e logs.
 * Funciona por socket unix ou TCP (recomendado: docker-socket-proxy só-leitura).
 */
class DockerMonitor
{
    private string $host;

    private string $version;

    private float $timeout;

    private string $filter;

    public function __construct(?array $config = null)
    {
        $config ??= config('system_monitor.docker', []);
        $this->host = trim((string) ($config['host'] ?? ''));
        $this->version = trim((string) ($config['api_version'] ?? 'v1.43'), '/');
        $this->timeout = (float) ($config['timeout'] ?? 4);
        $this->filter = (string) ($config['name_filter'] ?? '');
    }

    public function enabled(): bool
    {
        return $this->host !== '';
    }

    public function collect(): array
    {
        if (! $this->enabled()) {
            return [
                'available' => false,
                'reason' => 'Monitoramento do Docker não configurado (SYSTEM_MONITOR_DOCKER_HOST).',
                'items' => [],
                'summary' => null,
            ];
        }

        try {
            $response = $this->client()->get('/containers/json', ['all' => 'true']);
            if (! $response->successful()) {
                return $this->unavailable('Docker respondeu HTTP '.$response->status().'.');
            }
            $list = $response->json() ?? [];
        } catch (Throwable $e) {
            return $this->unavailable('Não foi possível falar com o Docker: '.SecretMasker::mask($e->getMessage()));
        }

        $list = array_values(array_filter($list, fn ($c) => $this->filter === '' || str_contains($this->nameOf($c), $this->filter)));
        $stats = $this->stats(array_column(array_filter($list, fn ($c) => ($c['State'] ?? '') === 'running'), 'Id'));

        $items = array_map(fn ($c) => $this->present($c, $stats[$c['Id']] ?? null), $list);
        usort($items, fn ($a, $b) => [$a['running'] ? 0 : 1, $a['name']] <=> [$b['running'] ? 0 : 1, $b['name']]);

        $running = count(array_filter($items, fn ($i) => $i['running']));
        $unhealthy = count(array_filter($items, fn ($i) => $i['health'] === 'unhealthy' || in_array($i['state'], ['restarting', 'dead'], true)));
        $memory = array_sum(array_map(fn ($i) => $i['memory_bytes'] ?? 0, $items));

        return [
            'available' => true,
            'reason' => null,
            'engine' => $this->engine(),
            'items' => $items,
            'summary' => [
                'total' => count($items),
                'running' => $running,
                'stopped' => count($items) - $running,
                'unhealthy' => $unhealthy,
                'memory_bytes' => $memory,
            ],
        ];
    }

    /** Últimas linhas de log de um container (stdout + stderr), com segredos mascarados. */
    public function logs(string $id, int $tail): ?array
    {
        if (! $this->enabled() || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/', $id)) {
            return null;
        }

        $response = $this->client()->timeout(max($this->timeout, 8))->get("/containers/{$id}/logs", [
            'stdout' => 'true', 'stderr' => 'true', 'timestamps' => 'true', 'tail' => $tail,
        ]);
        if ($response->status() === 404) {
            return null;
        }
        $response->throw();

        $lines = [];
        foreach ($this->demux($response->body()) as [$stream, $text]) {
            foreach (preg_split('/\r?\n/', rtrim($text, "\n")) as $line) {
                if ($line === '') {
                    continue;
                }
                $ts = null;
                if (preg_match('/^(\d{4}-\d{2}-\d{2}T[\d:.]+Z)\s(.*)$/s', $line, $m)) {
                    [$ts, $line] = [$m[1], $m[2]];
                }
                $lines[] = ['time' => $ts, 'stream' => $stream, 'message' => SecretMasker::mask($line)];
            }
        }

        return $lines;
    }

    /**
     * Logs de containers sem TTY vêm multiplexados: cabeçalho de 8 bytes
     * [stream, 0, 0, 0, tamanho (uint32 big-endian)] antes de cada bloco.
     *
     * @return list<array{0:string,1:string}>
     */
    public static function demux(string $body): array
    {
        $isMux = strlen($body) >= 8 && in_array(ord($body[0]), [0, 1, 2], true) && substr($body, 1, 3) === "\0\0\0";
        if (! $isMux) {
            return $body === '' ? [] : [['stdout', $body]];
        }

        $out = [];
        $offset = 0;
        $len = strlen($body);
        while ($offset + 8 <= $len) {
            $type = ord($body[$offset]);
            $size = unpack('N', substr($body, $offset + 4, 4))[1];
            $chunk = substr($body, $offset + 8, $size);
            $stream = $type === 2 ? 'stderr' : 'stdout';
            // Junta blocos consecutivos do mesmo stream (linhas podem vir quebradas em blocos).
            if ($out && $out[array_key_last($out)][0] === $stream) {
                $out[array_key_last($out)][1] .= $chunk;
            } else {
                $out[] = [$stream, $chunk];
            }
            $offset += 8 + $size;
        }

        return $out;
    }

    /** @param list<string> $ids */
    private function stats(array $ids): array
    {
        if (! $ids) {
            return [];
        }

        try {
            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn ($id) => $this->configure($pool->as($id))
                    ->timeout($this->timeout)
                    ->get("/containers/{$id}/stats", ['stream' => 'false']),
                $ids
            ));
        } catch (Throwable) {
            return [];
        }

        $out = [];
        foreach ($responses as $id => $response) {
            if ($response instanceof Response && $response->successful()) {
                $out[$id] = self::computeStats($response->json() ?? []);
            }
        }

        return $out;
    }

    /** Converte o JSON de /stats em CPU% e memória usada (mesma fórmula do `docker stats`). */
    public static function computeStats(array $s): array
    {
        $cpuDelta = ($s['cpu_stats']['cpu_usage']['total_usage'] ?? 0) - ($s['precpu_stats']['cpu_usage']['total_usage'] ?? 0);
        $sysDelta = ($s['cpu_stats']['system_cpu_usage'] ?? 0) - ($s['precpu_stats']['system_cpu_usage'] ?? 0);
        $online = $s['cpu_stats']['online_cpus'] ?? count($s['cpu_stats']['cpu_usage']['percpu_usage'] ?? []) ?: 1;
        $cpu = ($cpuDelta > 0 && $sysDelta > 0) ? round($cpuDelta / $sysDelta * $online * 100, 1) : 0.0;

        $usage = $s['memory_stats']['usage'] ?? null;
        $st = $s['memory_stats']['stats'] ?? [];
        $cache = $st['inactive_file'] ?? $st['total_inactive_file'] ?? $st['cache'] ?? 0;
        $mem = $usage !== null ? max(0, $usage - $cache) : null;
        $limit = $s['memory_stats']['limit'] ?? null;

        return [
            'cpu_percent' => $cpu,
            'memory_bytes' => $mem,
            'memory_limit_bytes' => $limit,
            'memory_percent' => ($mem !== null && $limit) ? round(100 * $mem / $limit, 1) : null,
        ];
    }

    private function present(array $c, ?array $stats): array
    {
        $status = (string) ($c['Status'] ?? '');
        $health = match (true) {
            str_contains($status, '(healthy)') => 'healthy',
            str_contains($status, '(unhealthy)') => 'unhealthy',
            str_contains($status, '(health: starting)') => 'starting',
            default => null,
        };
        $labels = $c['Labels'] ?? [];

        return [
            'id' => substr((string) $c['Id'], 0, 12),
            'name' => $this->nameOf($c),
            'image' => (string) ($c['Image'] ?? ''),
            'service' => $labels['com.docker.compose.service'] ?? null,
            'project' => $labels['com.docker.compose.project'] ?? null,
            'state' => (string) ($c['State'] ?? 'unknown'),
            'status' => $status,
            'running' => ($c['State'] ?? '') === 'running',
            'health' => $health,
            'created_at' => isset($c['Created']) ? date(DATE_ATOM, (int) $c['Created']) : null,
            'ports' => array_values(array_unique(array_map(
                fn ($p) => isset($p['PublicPort'])
                    ? ($p['IP'] ?? '').':'.$p['PublicPort'].'→'.$p['PrivatePort'].'/'.($p['Type'] ?? 'tcp')
                    : $p['PrivatePort'].'/'.($p['Type'] ?? 'tcp'),
                $c['Ports'] ?? []
            ))),
            'cpu_percent' => $stats['cpu_percent'] ?? null,
            'memory_bytes' => $stats['memory_bytes'] ?? null,
            'memory_limit_bytes' => $stats['memory_limit_bytes'] ?? null,
            'memory_percent' => $stats['memory_percent'] ?? null,
        ];
    }

    private function engine(): ?array
    {
        try {
            $r = $this->client()->get('/version');

            return $r->successful() ? ['version' => $r->json('Version'), 'api' => $r->json('ApiVersion')] : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function nameOf(array $c): string
    {
        return ltrim((string) ($c['Names'][0] ?? substr((string) ($c['Id'] ?? ''), 0, 12)), '/');
    }

    private function unavailable(string $reason): array
    {
        return ['available' => false, 'reason' => $reason, 'items' => [], 'summary' => null];
    }

    private function client(): PendingRequest
    {
        return $this->configure(Http::createPendingRequest())->timeout($this->timeout);
    }

    private function configure(PendingRequest $request): PendingRequest
    {
        if (str_starts_with($this->host, 'unix://')) {
            return $request->baseUrl('http://docker/'.$this->version)
                ->withOptions(['curl' => [CURLOPT_UNIX_SOCKET_PATH => substr($this->host, 7)]]);
        }
        $base = preg_replace('#^tcp://#', 'http://', $this->host);

        return $request->baseUrl(rtrim($base, '/').'/'.$this->version);
    }
}
