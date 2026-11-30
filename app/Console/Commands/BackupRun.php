<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

/**
 * Backup completo: banco (pg_dump, formato custom, como dono das tabelas) + arquivos enviados (storage/app),
 * empacotados e criptografados (AES-256, PBKDF2) com a senha BACKUP_PASSPHRASE, com SHA-256 ao lado.
 * Apaga apenas backups deste comando (erp-backup-*.tar.enc) mais antigos que BACKUP_KEEP_DAYS.
 * Restauração: scripts/backup-restaurar.sh (documentada em docs/guias/implantacao.md).
 */
class BackupRun extends Command
{
    protected $signature = 'erp:backup {--keep-days= : sobrescreve BACKUP_KEEP_DAYS}';

    protected $description = 'Gera o backup criptografado do banco e dos arquivos e aplica a retenção';

    public function handle(): int
    {
        $config = config('erp.backup');
        $passphrase = (string) ($config['passphrase'] ?? '');
        if (strlen($passphrase) < 16) {
            $this->error('Defina BACKUP_PASSPHRASE (16+ caracteres) — o backup nunca é gravado sem criptografia.');

            return self::FAILURE;
        }
        $dir = rtrim((string) $config['dir'], '/');
        File::ensureDirectoryExists($dir, 0700);
        $stamp = now()->utc()->format('Ymd-His');
        $work = "{$dir}/.tmp-{$stamp}";
        File::ensureDirectoryExists($work, 0700);
        $final = "{$dir}/erp-backup-{$stamp}.tar.enc";
        $db = config('database.connections.pgsql_owner');

        try {
            $this->step([$config['pg_dump'], '--format=custom', '--no-owner', '--no-privileges', '--host='.$db['host'], '--port='.$db['port'],
                '--username='.$db['username'], '--dbname='.$db['database'], '--file='.$work.'/database.dump'], ['PGPASSWORD' => (string) $db['password']], 'pg_dump');
            $this->step(['tar', '-czf', $work.'/files.tar.gz', '-C', storage_path('app'), '.'], [], 'arquivos');
            File::put($work.'/manifest.json', json_encode([
                'created_at' => now()->toIso8601String(), 'app' => config('app.name'), 'database' => $db['database'],
                'migrations' => (int) (DB::connection('pgsql_owner')->table('migrations')->max('batch') ?? 0),
            ], JSON_PRETTY_PRINT));
            $this->step(['tar', '-cf', $work.'/bundle.tar', '-C', $work, 'database.dump', 'files.tar.gz', 'manifest.json'], [], 'pacote');
            $this->step(['openssl', 'enc', '-aes-256-cbc', '-pbkdf2', '-iter', '200000', '-salt', '-in', $work.'/bundle.tar', '-out', $final, '-pass', 'env:BACKUP_PASSPHRASE'],
                ['BACKUP_PASSPHRASE' => $passphrase], 'criptografia');
            if (! File::exists($final) || File::size($final) === 0) {
                throw new \RuntimeException('o arquivo final não foi gerado.');
            }
            File::put($final.'.sha256', hash_file('sha256', $final).'  '.basename($final)."\n");
        } catch (\RuntimeException $e) {
            Log::error('erp:backup falhou', ['error' => $e->getMessage()]);
            $this->error('Backup falhou: '.$e->getMessage());

            return self::FAILURE;
        } finally {
            File::deleteDirectory($work);
        }

        $removed = $this->retention($dir, (int) ($this->option('keep-days') ?? $config['keep_days']));
        $this->info('Backup gerado: '.basename($final).' ('.number_format(File::size($final) / 1048576, 1, ',', '.')." MB). Antigos removidos: {$removed}.");
        Log::info('erp:backup concluído', ['file' => basename($final), 'removed' => $removed]);

        return self::SUCCESS;
    }

    /** @param  list<string>  $command @param  array<string, string>  $env */
    private function step(array $command, array $env, string $step): void
    {
        $result = Process::timeout(3600)->env($env)->run($command);
        if ($result->failed()) {
            throw new \RuntimeException("{$step}: ".trim($result->errorOutput() ?: $result->output()));
        }
    }

    /** Remove só os backups deste comando mais velhos que N dias (N ≥ 1). */
    private function retention(string $dir, int $keepDays): int
    {
        $limit = now()->subDays(max(1, $keepDays))->getTimestamp();
        $removed = 0;
        foreach (File::glob($dir.'/erp-backup-*.tar.enc') as $file) {
            if (File::lastModified($file) < $limit) {
                File::delete([$file, $file.'.sha256']);
                $removed++;
            }
        }

        return $removed;
    }
}
