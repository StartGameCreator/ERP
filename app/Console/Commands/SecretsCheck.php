<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Modules\Clinic\Models\Patient;
use App\Modules\Fiscal\Models\FiscalEmitter;
use App\Modules\Payments\Models\PaymentAccount;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Diagnóstico de segredos e configuração sensível (ADR 0029). Não mostra valores: só o que está certo, o que merece
 * atenção (ALERTA) e o que impede produção (ERRO). Sai com erro se houver ERRO.
 */
class SecretsCheck extends Command
{
    protected $signature = 'erp:secrets:check';

    protected $description = 'Confere chave, senhas, modo debug, cookies, permissões do .env e se os dados criptografados abrem';

    /** Senhas que nunca podem ir para produção. */
    private const WEAK = ['', 'password', 'secret', 'postgres', 'root', 'admin', '123456', 'guest', 'senha', 'erp'];

    /** @var list<array{0: string, 1: string, 2: string}> */
    private array $rows = [];

    public function handle(): int
    {
        $production = app()->environment('production');
        $key = (string) config('app.key');
        $this->add(str_starts_with($key, 'base64:') && strlen(base64_decode(substr($key, 7), true) ?: '') === 32 ? 'OK' : 'ERRO', 'APP_KEY', 'chave de 256 bits (php artisan key:generate)');
        $this->add($production && config('app.debug') ? 'ERRO' : 'OK', 'APP_DEBUG', $production ? 'desligado em produção' : 'ambiente '.app()->environment());
        if ($production) {
            $this->add(str_starts_with((string) config('app.url'), 'https://') ? 'OK' : 'ERRO', 'APP_URL', 'produção precisa de https');
            $this->add(config('session.secure') ? 'OK' : 'ERRO', 'SESSION_SECURE_COOKIE', 'cookie de sessão só por https');
        }

        $owner = config('database.connections.pgsql_owner.password');
        $app = config('erp.db_app_role.password');
        $this->add($this->weak((string) $owner) ? ($production ? 'ERRO' : 'ALERTA') : 'OK', 'DB_PASSWORD', 'senha do dono do banco');
        $this->add(config('erp.db_app_role.username') && ! $this->weak((string) $app) && $app !== $owner ? 'OK' : ($production ? 'ERRO' : 'ALERTA'), 'DB_APP_PASSWORD',
            'papel restrito da aplicação com senha própria (RLS)');
        try {
            $super = DB::selectOne('SELECT rolsuper, rolbypassrls FROM pg_roles WHERE rolname = current_user');
            $this->add(($super->rolsuper || $super->rolbypassrls) ? ($production ? 'ERRO' : 'ALERTA') : 'OK', 'Conexão da aplicação', 'sem superusuário nem BYPASSRLS');
        } catch (Throwable) {
            $this->add('ALERTA', 'Conexão da aplicação', 'não foi possível consultar o papel');
        }
        $this->add($this->weak((string) config('erp.rabbitmq.password')) && config('erp.rabbitmq.user') ? 'ALERTA' : 'OK', 'RABBITMQ_PASSWORD', 'senha da fila');
        if (config('erp.backup.enabled')) {
            $this->add(strlen((string) config('erp.backup.passphrase')) >= 16 ? 'OK' : 'ERRO', 'BACKUP_PASSPHRASE', '16+ caracteres, guardada fora do servidor');
        } else {
            $this->add($production ? 'ALERTA' : 'OK', 'BACKUP_ENABLED', $production ? 'backup automático desligado' : 'desligado (desenvolvimento)');
        }
        $env = base_path('.env');
        if (is_file($env)) {
            $mode = fileperms($env) & 0o777;
            $this->add(($mode & 0o007) === 0 ? 'OK' : ($production ? 'ERRO' : 'ALERTA'), '.env', sprintf('permissão %o (outros usuários não podem ler)', $mode));
        }
        $this->add($this->encryptedOpens() ? 'OK' : 'ERRO', 'Dados criptografados', 'abrem com a chave atual ou as anteriores (APP_PREVIOUS_KEYS)');

        $this->table(['Situação', 'Item', 'Detalhe'], $this->rows);
        $errors = count(array_filter($this->rows, fn ($r) => $r[0] === 'ERRO'));
        $this->line($errors ? "{$errors} erro(s): corrija antes de ir para produção." : 'Nenhum erro.');

        return $errors ? self::FAILURE : self::SUCCESS;
    }

    private function add(string $status, string $item, string $detail): void
    {
        $this->rows[] = [$status, $item, $detail];
    }

    private function weak(string $password): bool
    {
        return in_array(strtolower($password), self::WEAK, true) || strlen($password) < 12;
    }

    /** Uma amostra de cada tabela com campo criptografado: se a chave mudou sem APP_PREVIOUS_KEYS, não abre. */
    private function encryptedOpens(): bool
    {
        $samples = [
            [User::class, 'mfa_secret'], [FiscalEmitter::class, 'certificate_password'], [PaymentAccount::class, 'access_token'], [Patient::class, 'allergies'],
        ];
        foreach ($samples as [$model, $field]) {
            $row = $model::withoutGlobalScopes()->whereNotNull($field)->first();
            try {
                $row?->getAttribute($field);
            } catch (DecryptException) {
                return false;
            }
        }

        return true;
    }
}
