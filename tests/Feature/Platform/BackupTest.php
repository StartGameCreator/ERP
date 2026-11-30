<?php

namespace Tests\Feature\Platform;

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/** erp:backup: exige senha, chama pg_dump/tar/openssl na ordem, gera checksum e aplica a retenção só nos próprios arquivos. */
class BackupTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/erp-backup-test-'.bin2hex(random_bytes(4));
        config(['erp.backup.dir' => $this->dir, 'erp.backup.passphrase' => 'senha-forte-de-teste-123', 'erp.backup.keep_days' => 7]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_sem_senha_nao_grava_backup(): void
    {
        config(['erp.backup.passphrase' => 'curta']);
        Process::fake();
        $this->artisan('erp:backup')->assertFailed();
        Process::assertNothingRan();
    }

    public function test_gera_backup_criptografado_com_checksum_e_remove_so_os_antigos(): void
    {
        File::ensureDirectoryExists($this->dir);
        $old = $this->dir.'/erp-backup-20260101-000000.tar.enc';
        $recent = $this->dir.'/erp-backup-20261201-000000.tar.enc';
        $other = $this->dir.'/outro-arquivo-antigo.txt';
        foreach ([$old, $old.'.sha256', $recent, $other] as $f) {
            File::put($f, 'x');
        }
        touch($old, now()->subDays(30)->getTimestamp());
        touch($other, now()->subDays(30)->getTimestamp());
        touch($recent, now()->subDays(2)->getTimestamp());

        // Simula as ferramentas: o openssl "gera" o arquivo de saída.
        Process::fake(function (PendingProcess $process) {
            $cmd = $process->command;
            if (is_array($cmd) && $cmd[0] === 'openssl') {
                File::put($cmd[array_search('-out', $cmd, true) + 1], 'conteudo-criptografado');
            }

            return Process::result();
        });
        $this->artisan('erp:backup')->assertSuccessful();

        Process::assertRan(fn (PendingProcess $p) => $p->command[0] === 'pg_dump' && in_array('--format=custom', $p->command, true) && ($p->environment['PGPASSWORD'] ?? null) !== null);
        Process::assertRan(fn (PendingProcess $p) => $p->command[0] === 'openssl' && in_array('-pbkdf2', $p->command, true) && in_array('env:BACKUP_PASSPHRASE', $p->command, true)
            && $p->environment['BACKUP_PASSPHRASE'] === 'senha-forte-de-teste-123' && ! in_array('senha-forte-de-teste-123', $p->command, true));
        $created = collect(File::glob($this->dir.'/erp-backup-*.tar.enc'))->reject(fn ($f) => in_array($f, [$old, $recent], true))->values();
        $this->assertCount(1, $created);
        $this->assertStringStartsWith(hash('sha256', 'conteudo-criptografado'), File::get($created[0].'.sha256'));
        $this->assertFileDoesNotExist($old);
        $this->assertFileDoesNotExist($old.'.sha256');
        $this->assertFileExists($recent);
        $this->assertFileExists($other); // só apaga os próprios backups
        $this->assertSame([], File::glob($this->dir.'/.tmp-*'));
    }

    public function test_falha_do_pg_dump_interrompe_sem_deixar_lixo(): void
    {
        Process::fake(fn (PendingProcess $p) => $p->command[0] === 'pg_dump' ? Process::result(errorOutput: 'connection refused', exitCode: 1) : Process::result());
        $this->artisan('erp:backup')->expectsOutputToContain('connection refused')->assertFailed();
        $this->assertSame([], File::glob($this->dir.'/erp-backup-*'));
        $this->assertSame([], File::glob($this->dir.'/.tmp-*'));
    }
}
