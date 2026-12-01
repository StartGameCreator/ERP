<?php

namespace App\Modules\System\Services;

use App\Modules\System\Support\SecretMasker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Predis\Client;
use Throwable;

/**
 * Verificações ativas das dependências da aplicação.
 * Cada item: key, name, status (operational|degraded|down|disabled), message, metrics[].
 */
class ServiceChecks
{
    public function __construct(private LogReader $logs) {}

    /** @return list<array> */
    public function all(): array
    {
        return array_values(array_filter([
            $this->database(),
            $this->redis(),
            $this->storage(),
            $this->queue(),
            $this->log(),
            ...$this->tcp(),
        ]));
    }

    public function database(): array
    {
        $conn = DB::connection();
        try {
            $start = hrtime(true);
            $conn->select('select 1');
            $latency = (hrtime(true) - $start) / 1e6;
        } catch (Throwable $e) {
            return $this->item('database', 'Banco de dados', 'down', 'Falha ao conectar: '.$this->short($e), []);
        }

        $driver = $conn->getDriverName();
        $metrics = [['label' => 'Latência', 'value' => $this->ms($latency)]];
        if ($size = $this->databaseSize($driver)) {
            $metrics[] = ['label' => 'Tamanho', 'value' => $size];
        }

        return $this->item('database', 'Banco de dados', $latency > 500 ? 'degraded' : 'operational', "Conexão ativa ({$driver})", $metrics, ['latency_ms' => round($latency, 2)]);
    }

    public function redis(): ?array
    {
        $usesRedis = in_array('redis', [config('cache.default'), config('session.driver'), config('queue.default')], true)
            || config('database.redis.default.host');
        if (! $usesRedis || ! extension_loaded('redis') && ! class_exists(Client::class)) {
            return $this->item('redis', 'Redis', 'disabled', 'Não utilizado por esta instalação', []);
        }

        try {
            $start = hrtime(true);
            Redis::connection()->command('ping');
            $latency = (hrtime(true) - $start) / 1e6;
            $info = (array) Redis::connection()->command('info', ['memory']);
        } catch (Throwable $e) {
            $required = in_array('redis', [config('cache.default'), config('session.driver'), config('queue.default')], true);

            return $this->item('redis', 'Redis', $required ? 'down' : 'degraded', 'Sem resposta: '.$this->short($e), []);
        }

        $metrics = [['label' => 'Latência', 'value' => $this->ms($latency)]];
        $mem = $info['used_memory'] ?? ($info['Memory']['used_memory'] ?? null);
        if (is_numeric($mem)) {
            $metrics[] = ['label' => 'Memória', 'value' => self::bytes((int) $mem)];
        }

        return $this->item('redis', 'Redis', 'operational', 'Cache e sessões acessíveis', $metrics, ['latency_ms' => round($latency, 2)]);
    }

    public function storage(): array
    {
        $path = storage_path();
        $writable = $this->canWrite($path.'/framework');
        $total = @disk_total_space($path);
        $free = @disk_free_space($path);
        $freePct = ($total && $free !== false) ? round(100 * $free / $total, 1) : null;

        $status = ! $writable ? 'down' : (($freePct !== null && $freePct < 8) ? 'degraded' : 'operational');
        $message = $writable ? 'Volume persistente gravável' : 'storage/ sem permissão de escrita';

        return $this->item('storage', 'Armazenamento', $status, $message, array_filter([
            $freePct !== null ? ['label' => 'Espaço livre', 'value' => str_replace('.', ',', (string) $freePct).'%'] : null,
        ]), ['free_percent' => $freePct, 'writable' => $writable]);
    }

    public function queue(): array
    {
        $connection = (string) config('queue.default');
        $driver = (string) config("queue.connections.{$connection}.driver", $connection);
        $pending = null;

        try {
            if ($driver === 'database') {
                $table = config("queue.connections.{$connection}.table", 'jobs');
                $pending = Schema::hasTable($table) ? DB::table($table)->count() : null;
            } elseif ($driver === 'redis') {
                $queue = config("queue.connections.{$connection}.queue", 'default');
                $pending = (int) Redis::connection(config("queue.connections.{$connection}.connection", 'default'))
                    ->command('llen', ['queues:'.$queue]);
            }
        } catch (Throwable $e) {
            return $this->item('queue', 'Filas', 'down', 'Não foi possível ler a fila: '.$this->short($e), []);
        }

        $failed = null;
        try {
            $failedTable = config('queue.failed.table', 'failed_jobs');
            $failed = Schema::hasTable($failedTable) ? DB::table($failedTable)->count() : null;
            $failed24h = $failed ? DB::table($failedTable)->where('failed_at', '>=', now()->subDay())->count() : 0;
        } catch (Throwable) {
            $failed24h = 0;
        }

        $status = $failed24h > 0 ? 'degraded' : 'operational';
        $message = match (true) {
            $driver === 'sync' => 'Execução síncrona (sem worker)',
            $failed24h > 0 => "{$failed24h} falha(s) nas últimas 24h",
            default => 'Sem falhas registradas',
        };

        return $this->item('queue', 'Filas', $status, $message, array_values(array_filter([
            $pending !== null ? ['label' => 'Pendentes', 'value' => (string) $pending] : null,
            $failed !== null ? ['label' => 'Falhas', 'value' => (string) $failed] : null,
        ])), ['driver' => $driver, 'pending' => $pending, 'failed' => $failed, 'failed_24h' => $failed24h]);
    }

    public function log(): array
    {
        $file = $this->logs->currentFile();
        if (! $file) {
            return $this->item('log', 'Log Laravel', 'operational', 'Nenhum arquivo de log ainda (sem erros gravados)', []);
        }
        $readable = is_readable($file);
        $size = $readable ? filesize($file) : 0;
        $errors = $readable ? $this->logs->countRecentErrors() : 0;

        return $this->item(
            'log',
            'Log Laravel',
            ! $readable ? 'down' : ($errors > 0 ? 'degraded' : 'operational'),
            ! $readable ? 'Arquivo de log sem permissão de leitura' : ($errors > 0 ? "{$errors} erro(s) na última hora" : 'Leitura em tempo real disponível'),
            [['label' => 'Tamanho', 'value' => self::bytes((int) $size)]],
            ['size_bytes' => $size, 'errors_last_hour' => $errors]
        );
    }

    /** @return list<array> */
    private function tcp(): array
    {
        $out = [];
        foreach ((array) config('system_monitor.tcp_checks', []) as $name => $target) {
            [$host, $port] = array_pad(explode(':', (string) $target, 2), 2, null);
            $start = hrtime(true);
            $socket = @fsockopen((string) $host, (int) $port, $errno, $errstr, 2.0);
            $latency = (hrtime(true) - $start) / 1e6;
            if ($socket) {
                fclose($socket);
                $out[] = $this->item('tcp-'.strtolower((string) $name), (string) $name, 'operational', 'Porta acessível', [['label' => 'Latência', 'value' => $this->ms($latency)]]);
            } else {
                $out[] = $this->item('tcp-'.strtolower((string) $name), (string) $name, 'down', 'Sem conexão: '.($errstr ?: 'recusada'), []);
            }
        }

        return $out;
    }

    private function databaseSize(string $driver): ?string
    {
        try {
            return match ($driver) {
                'pgsql' => self::bytes((int) DB::selectOne('select pg_database_size(current_database()) as s')->s),
                'mysql', 'mariadb' => self::bytes((int) DB::selectOne('select sum(data_length + index_length) as s from information_schema.tables where table_schema = database()')->s),
                'sqlite' => ($f = DB::connection()->getDatabaseName()) && is_file($f) ? self::bytes((int) filesize($f)) : null,
                default => null,
            };
        } catch (Throwable) {
            return null;
        }
    }

    private function canWrite(string $dir): bool
    {
        if (! is_dir($dir) || ! is_writable($dir)) {
            return false;
        }
        $probe = $dir.'/.health-'.bin2hex(random_bytes(4));
        $ok = @file_put_contents($probe, '1') !== false;
        @unlink($probe);

        return $ok;
    }

    private function item(string $key, string $name, string $status, string $message, array $metrics, array $raw = []): array
    {
        return compact('key', 'name', 'status', 'message', 'metrics', 'raw');
    }

    private function ms(float $ms): string
    {
        return ($ms < 10 ? number_format($ms, 1, ',', '.') : number_format($ms, 0, ',', '.')).' ms';
    }

    private function short(Throwable $e): string
    {
        return mb_substr(SecretMasker::mask($e->getMessage()), 0, 180);
    }

    public static function bytes(int|float $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        while ($bytes >= 1024 && $i < count($units) - 1) {
            $bytes /= 1024;
            $i++;
        }

        return number_format($bytes, $i === 0 ? 0 : 1, ',', '.').' '.$units[$i];
    }
}
