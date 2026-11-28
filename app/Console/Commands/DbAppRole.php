<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Cria/atualiza o papel restrito do PostgreSQL usado pela aplicação (sujeito ao RLS) e concede
 * acesso às tabelas. Roda com o dono das tabelas (conexão pgsql_owner). Idempotente.
 */
class DbAppRole extends Command
{
    protected $signature = 'erp:db:app-role {--database=* : bancos que recebem as permissões (padrão: DB_DATABASE)}';

    protected $description = 'Cria o papel restrito do banco (sem superusuário, sujeito ao RLS) e concede acesso às tabelas';

    public function handle(): int
    {
        $role = (string) config('erp.db_app_role.username');
        $password = (string) config('erp.db_app_role.password');
        $owner = (string) config('database.connections.pgsql_owner.username');

        if (! preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $role) || $password === '') {
            $this->error('Defina DB_APP_USERNAME (letras minúsculas, números e _) e DB_APP_PASSWORD no .env.');

            return self::FAILURE;
        }
        if ($role === $owner) {
            $this->error('DB_APP_USERNAME deve ser diferente de DB_USERNAME (o dono das tabelas ignora o RLS).');

            return self::FAILURE;
        }

        $databases = $this->option('database') ?: [(string) config('database.connections.pgsql_owner.database')];
        $admin = DB::connection('pgsql_owner');
        $quotedPassword = $admin->getPdo()->quote($password);

        $admin->unprepared("DO \$\$ BEGIN IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = '{$role}') THEN CREATE ROLE {$role} LOGIN; END IF; END \$\$;");
        $admin->unprepared("ALTER ROLE {$role} WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS PASSWORD {$quotedPassword}");
        $this->info("Papel {$role}: ok (sem superusuário, sujeito ao RLS).");

        foreach ($databases as $database) {
            if (! preg_match('/^[A-Za-z0-9_]+$/', $database)) {
                $this->error("Nome de banco inválido: {$database}");

                return self::FAILURE;
            }

            config(['database.connections.pgsql_owner_grant' => ['database' => $database] + config('database.connections.pgsql_owner')]);
            DB::purge('pgsql_owner_grant');
            DB::connection('pgsql_owner_grant')->unprepared(<<<SQL
GRANT CONNECT ON DATABASE {$database} TO {$role};
GRANT USAGE ON SCHEMA public TO {$role};
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO {$role};
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO {$role};
ALTER DEFAULT PRIVILEGES FOR ROLE {$owner} IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO {$role};
ALTER DEFAULT PRIVILEGES FOR ROLE {$owner} IN SCHEMA public GRANT USAGE, SELECT ON SEQUENCES TO {$role};
SQL);
            DB::purge('pgsql_owner_grant');
            $this->info("Permissões em {$database}: ok.");
        }

        return self::SUCCESS;
    }
}
