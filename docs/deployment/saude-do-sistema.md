# Saúde do sistema (`/system`)

Painel do **administrador da plataforma** com o estado da VPS, dos serviços do Laravel,
dos containers Docker, do projeto e dos logs. Nada é simulado: se uma fonte não estiver
acessível, o painel mostra "indisponível" e o motivo.

| Aba | O que mostra | Fonte |
|---|---|---|
| Visão geral | Estado geral, CPU, RAM, disco, containers, cartões de serviço | tudo abaixo |
| VPS e VM | Hostname, SO, kernel, virtualização, uptime, carga, swap, rede | `/proc`, `/sys`, `/etc/os-release` |
| Containers | Estado, healthcheck, CPU, memória, portas e **logs** de cada container | Docker Engine API (só GET) |
| Projeto | Laravel/PHP, ambiente, debug, migrações, drivers, OPcache, caches | Laravel |
| Logs | `storage/logs/laravel*.log` com filtro por nível, busca e stack trace | arquivo de log |

Serviços verificados: banco (latência + tamanho), Redis (ping + memória), armazenamento
(escrita real em `storage/` + espaço livre), filas (pendentes + falhas nas últimas 24h),
log do Laravel (erros na última hora) e RabbitMQ (conexão TCP, se `RABBITMQ_HOST` existir).

O estado geral vira **Atenção** ou **Crítico** quando: CPU/RAM/disco passam dos limites
(`config/system_monitor.php`), um serviço falha, um container está parado/unhealthy/reiniciando,
há migrações pendentes, a aplicação está em manutenção ou `APP_DEBUG` está ligado em produção.

## Segurança
- API: `GET /api/v1/system/health`, `/system/logs`, `/system/containers/{id}/logs`.
  Exigem login, a permissão `system.monitor` **e** `is_platform_admin` (dados de infraestrutura
  atravessam todos os tenants, então nem um papel de tenant com a permissão abre o painel).
- Senhas, tokens, `Bearer`, `APP_KEY`, JWTs, credenciais em URLs e chaves PEM são mascarados
  no servidor antes de sair (`App\Modules\System\Support\SecretMasker`).
- Abrir os logs de um container grava o evento de auditoria `system.container_logs.viewed`.
- O Laravel **não** recebe o `docker.sock`. Use o `docker-socket-proxy` só-leitura (abaixo):
  ele libera apenas `GET /containers/*` e `/version`; qualquer `POST` (parar, apagar, exec) recebe 403.

## Variáveis do Laravel (`.env` da aplicação)
```dotenv
SYSTEM_MONITOR_DOCKER_HOST=tcp://docker-proxy:2375   # vazio = aba Containers desativada
SYSTEM_MONITOR_DOCKER_FILTER=                        # ex.: erp_ para listar só os containers do projeto
SYSTEM_MONITOR_PROC_PATH=/host/proc                  # /proc do host montado (padrão: /proc)
SYSTEM_MONITOR_SYS_PATH=/host/sys
SYSTEM_MONITOR_OS_RELEASE=/host/os-release
SYSTEM_MONITOR_DISK_PATH=/host/root                  # partição medida em "Disco da VPS"
SYSTEM_MONITOR_HOST_LABEL=srv2179676                 # opcional: nome exibido
```

## Desenvolvimento
O `docker-compose.yml` já sobe o `docker-proxy` em `127.0.0.1:2375`. No `.env` do Laravel:
`SYSTEM_MONITOR_DOCKER_HOST=tcp://127.0.0.1:2375`. Rodando o PHP direto no host, `/proc` já é o da máquina.

## Produção (Laravel dentro de container)
Dentro de um container, `/proc` e o disco são os do container. Para ver a VPS inteira,
monte os do host **somente leitura** e não publique a porta do proxy:

```yaml
services:
  app:
    # ...
    environment:
      SYSTEM_MONITOR_DOCKER_HOST: tcp://docker-proxy:2375
      SYSTEM_MONITOR_PROC_PATH: /host/proc
      SYSTEM_MONITOR_SYS_PATH: /host/sys
      SYSTEM_MONITOR_OS_RELEASE: /host/os-release
      SYSTEM_MONITOR_DISK_PATH: /host/root
    volumes:
      - /proc:/host/proc:ro
      - /sys:/host/sys:ro
      - /etc/os-release:/host/os-release:ro
      - /:/host/root:ro          # só para medir o espaço da partição
  docker-proxy:
    image: tecnativa/docker-socket-proxy:v0.4.1
    environment: { CONTAINERS: 1, VERSION: 1, POST: 0, DISABLE_IPV6: 1 }
    volumes: ["/var/run/docker.sock:/var/run/docker.sock:ro"]
    # sem "ports": acessível só pela rede interna do compose
```

Depois do deploy, rode `php artisan db:seed --class=RolesAndPermissionsSeeder` para criar a
permissão `system.monitor`.
