# Filas, worker e agendador

- **Driver:** `vladimir-yuldashev/laravel-queue-rabbitmq` ^14.5 (compatível com Laravel 13, confirmado em 14/11/2026).
- **Conexão:** `queue.connections.rabbitmq`, montada em `App\Modules\Shared\SharedServiceProvider` a partir de `config/erp.php` (variáveis `RABBITMQ_*`). Fila padrão: `erp.default` (`RABBITMQ_QUEUE`).
- **Em desenvolvimento:** `bash scripts/iniciar.sh` sobe `queue:work rabbitmq` e `schedule:work` (logs em `.run/queue.log` e `.run/scheduler.log`).
- **Teste da fila:** `php artisan erp:queue:check` envia um `HeartbeatJob` e confirma que o worker o processou.
- **Testes automatizados:** usam `QUEUE_CONNECTION=sync` (forçado no `phpunit.xml`); não dependem do RabbitMQ.
- **Jobs atuais:** `HeartbeatJob` (diagnóstico), `PurgeExpiredTokensJob` (diário, 03:00), `SecurityAlert` (notificação de segurança, em fila).
- **Produção (Fase 20):** supervisor/systemd para `queue:work` e cron `* * * * * php artisan schedule:run`.

## Observação para a Fase 3 (multi-tenancy)
O worker roda sem contexto de empresa. Todo job que acessa dados de um tenant deve carregar o `tenant_id` e abrir o contexto explicitamente.

## Logs
Canais (em `storage/logs`): `app` (14 dias), `security` (90 dias: logins falhos, bloqueios, MFA, 403/429), `audit` (365 dias, espelho da tabela `audit_logs`). Nunca registrar senhas, tokens ou segredos.
