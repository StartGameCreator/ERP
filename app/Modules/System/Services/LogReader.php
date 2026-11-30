<?php

namespace App\Modules\System\Services;

use App\Modules\System\Support\SecretMasker;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Lê o fim do log do Laravel (single/daily) sem carregar o arquivo inteiro,
 * agrupa cada entrada com seu stack trace e mascara segredos.
 */
class LogReader
{
    public const LEVELS = ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];

    private const ENTRY = '/^\[(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:[+-]\d{2}:?\d{2}|Z)?)\]\s+([\w-]+)\.(\w+):\s?(.*)$/';

    public function __construct(private ?string $directory = null) {}

    /** Arquivo de log mais recente (laravel.log ou laravel-AAAA-MM-DD.log). */
    public function currentFile(): ?string
    {
        $dir = $this->directory ?? storage_path('logs');
        $files = array_merge(glob($dir.'/laravel.log') ?: [], glob($dir.'/laravel-*.log') ?: []);
        if (! $files) {
            return null;
        }
        usort($files, fn ($a, $b) => (@filemtime($b) ?: 0) <=> (@filemtime($a) ?: 0));

        return $files[0];
    }

    /**
     * @param  array{level?:?string, search?:?string, limit?:?int}  $filters
     * @return array{file:?string, size_bytes:int, truncated:bool, entries:list<array>, counts:array<string,int>}
     */
    public function read(array $filters = []): array
    {
        $file = $this->currentFile();
        $empty = ['file' => $file ? basename($file) : null, 'size_bytes' => 0, 'truncated' => false, 'entries' => [], 'counts' => []];
        if (! $file || ! is_readable($file)) {
            return $empty;
        }

        $size = (int) filesize($file);
        $tailBytes = (int) config('system_monitor.logs.tail_bytes', 1024 * 1024);
        $limit = min((int) ($filters['limit'] ?? 200), (int) config('system_monitor.logs.max_entries', 500));
        $minLevel = $filters['level'] ?? null;
        $minIndex = $minLevel ? array_search($minLevel, self::LEVELS, true) : false;
        $search = trim((string) ($filters['search'] ?? ''));

        $entries = $this->parse($this->tail($file, $tailBytes));
        $counts = array_count_values(array_column($entries, 'level'));

        $entries = array_filter($entries, function ($e) use ($minIndex, $search) {
            if ($minIndex !== false && (array_search($e['level'], self::LEVELS, true) ?: 0) < $minIndex) {
                return false;
            }

            return $search === '' || mb_stripos($e['message'].' '.($e['context'] ?? ''), $search) !== false;
        });

        $entries = array_slice(array_reverse(array_values($entries)), 0, $limit);

        return [
            'file' => basename($file),
            'size_bytes' => $size,
            'truncated' => $size > $tailBytes,
            'entries' => $entries,
            'counts' => $counts,
        ];
    }

    /** Erros (error ou mais grave) registrados na última hora. */
    public function countRecentErrors(int $minutes = 60): int
    {
        $file = $this->currentFile();
        if (! $file || ! is_readable($file)) {
            return 0;
        }
        $since = now()->subMinutes($minutes);
        $severe = array_slice(self::LEVELS, 4);
        $n = 0;
        foreach ($this->parse($this->tail($file, 256 * 1024)) as $e) {
            if (in_array($e['level'], $severe, true) && $e['time'] && CarbonImmutable::parse($e['time'])->gte($since)) {
                $n++;
            }
        }

        return $n;
    }

    /** @return list<array{time:?string, env:string, level:string, message:string, context:?string}> */
    public function parse(string $text): array
    {
        $entries = [];
        $current = null;
        foreach (preg_split('/\r?\n/', $text) as $line) {
            if (preg_match(self::ENTRY, $line, $m)) {
                if ($current) {
                    $entries[] = $this->finish($current);
                }
                $current = ['time' => $m[1], 'env' => $m[2], 'level' => strtolower($m[3]), 'message' => $m[4], 'extra' => []];
            } elseif ($current) {
                $current['extra'][] = $line;
            }
        }
        if ($current) {
            $entries[] = $this->finish($current);
        }

        return $entries;
    }

    private function finish(array $e): array
    {
        $context = rtrim(implode("\n", $e['extra']));
        $message = $e['message'];
        // Mensagens longas (exceção + contexto JSON) ficam com o resumo na primeira linha.
        if (mb_strlen($message) > 600) {
            $context = mb_substr($message, 600)."\n".$context;
            $message = mb_substr($message, 0, 600).'…';
        }
        try {
            $time = CarbonImmutable::parse($e['time'], config('app.timezone'))->toIso8601String();
        } catch (Throwable) {
            $time = null;
        }

        return [
            'id' => substr(sha1($e['time'].$e['message']), 0, 12),
            'time' => $time,
            'env' => $e['env'],
            'level' => in_array($e['level'], self::LEVELS, true) ? $e['level'] : 'info',
            'message' => SecretMasker::mask($message),
            'context' => $context !== '' ? SecretMasker::mask(mb_substr($context, 0, 20000)) : null,
        ];
    }

    /** Últimos $bytes do arquivo, começando numa linha inteira. */
    private function tail(string $file, int $bytes): string
    {
        $size = (int) filesize($file);
        $h = @fopen($file, 'rb');
        if (! $h) {
            return '';
        }
        $start = max(0, $size - $bytes);
        fseek($h, $start);
        $data = (string) stream_get_contents($h);
        fclose($h);
        if ($start > 0 && ($nl = strpos($data, "\n")) !== false) {
            $data = substr($data, $nl + 1);
        }

        return $data;
    }
}
