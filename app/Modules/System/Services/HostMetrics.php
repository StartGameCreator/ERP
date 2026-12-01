<?php

namespace App\Modules\System\Services;

/**
 * Métricas reais do servidor lidas do procfs/sysfs (Linux).
 * CPU e rede usam duas amostras separadas por um curto intervalo.
 */
class HostMetrics
{
    private string $proc;

    private string $sys;

    public function __construct(?string $procPath = null, ?string $sysPath = null, private int $sampleMicros = 250_000)
    {
        $this->proc = rtrim($procPath ?? config('system_monitor.proc_path', '/proc'), '/');
        $this->sys = rtrim($sysPath ?? config('system_monitor.sys_path', '/sys'), '/');
    }

    public function collect(): array
    {
        if (! is_readable($this->proc.'/stat')) {
            return ['available' => false, 'reason' => 'procfs não disponível em '.$this->proc.' (servidor não-Linux?).'];
        }

        $cpuA = $this->readCpu();
        $netA = $this->readNet();
        usleep($this->sampleMicros);
        $cpuB = $this->readCpu();
        $netB = $this->readNet();
        $seconds = $this->sampleMicros / 1_000_000;

        return [
            'available' => true,
            'hostname' => $this->hostname(),
            'os' => $this->osName(),
            'kernel' => $this->firstLine($this->proc.'/sys/kernel/osrelease'),
            'virtualization' => $this->virtualization(),
            'uptime_seconds' => $this->uptime(),
            'cpu' => $this->cpu($cpuA, $cpuB),
            'memory' => $this->memory(),
            'disk' => $this->disk((string) config('system_monitor.disk_path', '/')),
            'network' => $this->network($netA, $netB, $seconds),
        ];
    }

    /** @return array{total:int, idle:int}|null */
    private function readCpu(): ?array
    {
        $line = $this->firstLine($this->proc.'/stat');
        if (! $line || ! str_starts_with($line, 'cpu ')) {
            return null;
        }
        $v = array_map('intval', preg_split('/\s+/', trim(substr($line, 4))));
        // user nice system idle iowait irq softirq steal (guest já está em user)
        $idle = ($v[3] ?? 0) + ($v[4] ?? 0);
        $total = array_sum(array_slice($v, 0, 8));

        return ['total' => $total, 'idle' => $idle];
    }

    private function cpu(?array $a, ?array $b): array
    {
        $cores = $this->cpuCount();
        $load = $this->firstLine($this->proc.'/loadavg');
        $loads = $load ? array_map('floatval', array_slice(explode(' ', $load), 0, 3)) : null;

        $percent = null;
        if ($a && $b && $b['total'] > $a['total']) {
            $dt = $b['total'] - $a['total'];
            $percent = round(100 * (1 - ($b['idle'] - $a['idle']) / $dt), 1);
            $percent = max(0.0, min(100.0, $percent));
        }

        return [
            'percent' => $percent,
            'cores' => $cores,
            'load' => $loads ? ['1m' => $loads[0], '5m' => $loads[1], '15m' => $loads[2]] : null,
            'model' => $this->cpuModel(),
        ];
    }

    private function cpuCount(): ?int
    {
        $stat = @file($this->proc.'/stat', FILE_IGNORE_NEW_LINES) ?: [];
        $n = count(array_filter($stat, fn ($l) => preg_match('/^cpu\d+\s/', $l)));

        return $n ?: null;
    }

    private function cpuModel(): ?string
    {
        $info = @file_get_contents($this->proc.'/cpuinfo');
        if ($info && preg_match('/^model name\s*:\s*(.+)$/m', $info, $m)) {
            return trim($m[1]);
        }

        return null;
    }

    private function memory(): ?array
    {
        $raw = @file_get_contents($this->proc.'/meminfo');
        if (! $raw) {
            return null;
        }
        $kb = [];
        foreach (explode("\n", $raw) as $line) {
            if (preg_match('/^(\w+):\s+(\d+)/', $line, $m)) {
                $kb[$m[1]] = (int) $m[2];
            }
        }
        $total = ($kb['MemTotal'] ?? 0) * 1024;
        if ($total <= 0) {
            return null;
        }
        $available = ($kb['MemAvailable'] ?? (($kb['MemFree'] ?? 0) + ($kb['Cached'] ?? 0) + ($kb['Buffers'] ?? 0))) * 1024;
        $used = max(0, $total - $available);
        $swapTotal = ($kb['SwapTotal'] ?? 0) * 1024;
        $swapUsed = max(0, $swapTotal - ($kb['SwapFree'] ?? 0) * 1024);

        return [
            'total_bytes' => $total,
            'used_bytes' => $used,
            'available_bytes' => $available,
            'percent' => round(100 * $used / $total, 1),
            'swap_total_bytes' => $swapTotal,
            'swap_used_bytes' => $swapUsed,
        ];
    }

    public function disk(string $path): ?array
    {
        $total = @disk_total_space($path);
        $free = @disk_free_space($path);
        if (! $total || $free === false) {
            return null;
        }
        $used = $total - $free;

        return [
            'path' => $path,
            'total_bytes' => (int) $total,
            'used_bytes' => (int) $used,
            'free_bytes' => (int) $free,
            'percent' => round(100 * $used / $total, 1),
        ];
    }

    /** @return array{rx:int, tx:int}|null bytes acumulados, sem a interface loopback e virtuais do Docker */
    private function readNet(): ?array
    {
        // /1/net/dev = rede do PID 1 daquele procfs (com o /proc do host montado, a rede da VPS).
        $lines = @file($this->proc.'/1/net/dev', FILE_IGNORE_NEW_LINES) ?: @file($this->proc.'/net/dev', FILE_IGNORE_NEW_LINES);
        if (! $lines) {
            return null;
        }
        $rx = $tx = 0;
        foreach (array_slice($lines, 2) as $line) {
            [$iface, $data] = array_pad(explode(':', $line, 2), 2, '');
            $iface = trim($iface);
            if ($iface === 'lo' || preg_match('/^(veth|docker|br-|virbr)/', $iface)) {
                continue;
            }
            $f = preg_split('/\s+/', trim($data));
            $rx += (int) ($f[0] ?? 0);
            $tx += (int) ($f[8] ?? 0);
        }

        return ['rx' => $rx, 'tx' => $tx];
    }

    private function network(?array $a, ?array $b, float $seconds): ?array
    {
        if (! $a || ! $b) {
            return null;
        }

        return [
            'rx_bytes_per_sec' => round(max(0, $b['rx'] - $a['rx']) / $seconds, 1),
            'tx_bytes_per_sec' => round(max(0, $b['tx'] - $a['tx']) / $seconds, 1),
            'rx_total_bytes' => $b['rx'],
            'tx_total_bytes' => $b['tx'],
        ];
    }

    private function hostname(): ?string
    {
        $file = config('system_monitor.hostname_file');

        return config('system_monitor.host_label')
            ?: ($file ? $this->firstLine((string) $file) : null)
            ?: (gethostname() ?: null);
    }

    private function uptime(): ?int
    {
        $line = $this->firstLine($this->proc.'/uptime');

        return $line ? (int) explode(' ', $line)[0] : null;
    }

    private function osName(): ?string
    {
        $raw = @file_get_contents((string) config('system_monitor.os_release', '/etc/os-release'));
        if ($raw && preg_match('/^PRETTY_NAME="?([^"\n]+)"?$/m', $raw, $m)) {
            return $m[1];
        }

        return php_uname('s').' '.php_uname('r');
    }

    private function virtualization(): ?string
    {
        $product = $this->firstLine($this->sys.'/class/dmi/id/product_name');
        $vendor = $this->firstLine($this->sys.'/class/dmi/id/sys_vendor');
        $known = [
            'KVM' => 'KVM / QEMU', 'QEMU' => 'KVM / QEMU', 'VMware' => 'VMware', 'VirtualBox' => 'VirtualBox',
            'Xen' => 'Xen', 'Microsoft' => 'Hyper-V', 'Amazon EC2' => 'AWS (Nitro)', 'Google' => 'Google Compute',
            'DigitalOcean' => 'KVM (DigitalOcean)', 'Hetzner' => 'KVM (Hetzner)',
        ];
        foreach ($known as $needle => $label) {
            if (stripos((string) $product, $needle) !== false || stripos((string) $vendor, $needle) !== false) {
                return $label;
            }
        }
        $cpuinfo = (string) @file_get_contents($this->proc.'/cpuinfo');
        if (preg_match('/^flags\s*:.*\bhypervisor\b/m', $cpuinfo)) {
            return trim(($vendor ?: 'Máquina virtual').($product ? " ({$product})" : ''));
        }

        return $product || $vendor ? trim("{$vendor} {$product}") : null;
    }

    private function firstLine(string $file): ?string
    {
        if (! is_readable($file)) {
            return null;
        }
        $h = @fopen($file, 'r');
        if (! $h) {
            return null;
        }
        $line = fgets($h);
        fclose($h);

        return $line === false ? null : trim($line);
    }
}
