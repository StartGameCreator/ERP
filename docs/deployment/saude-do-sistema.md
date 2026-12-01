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

## Produção (este repositório)
Acrescente `-f docker-compose.monitor.yml` aos comandos do `docs/guias/implantacao.md`:

```bash
C="docker compose --env-file .env -f docker-compose.production.yml -f docker-compose.proxy.yml -f docker-compose.monitor.yml"
$C build app && $C --profile migrate run --rm migrate && $C up -d
```

O `migrate` já roda o `RolesAndPermissionsSeeder`, que cria a permissão `system.monitor`.
O deploy também pode ser disparado pelo GitHub: veja `.github/workflows/deploy.yml`.

## Publicar pelo GitHub
1. Na VPS, a pasta do sistema precisa ser um `git clone` deste repositório, com o `.env` de produção.
2. Crie um usuário SSH com acesso ao Docker e gere uma chave só para o deploy (`ssh-keygen -t ed25519`);
   a pública vai no `~/.ssh/authorized_keys` dele.
3. No GitHub: Settings → Secrets and variables → Actions → crie `VPS_HOST`, `VPS_USER`, `VPS_SSH_KEY`
   (chave privada), `VPS_PATH` e, se não for 22, `VPS_PORT`.
4. Actions → **Deploy na VPS** → Run workflow → escolha o branch.

O deploy só avança o código (`git merge --ff-only`): se houver alterações feitas à mão no servidor,
ele para sem sobrescrever nada.

## Desenvolvimento
Rodando o PHP direto na máquina, `/proc` já é o do host. Para a aba Containers, suba o proxy só-leitura:

```bash
docker run -d --name erp_docker_proxy -e CONTAINERS=1 -e VERSION=1 -e POST=0 -e DISABLE_IPV6=1 -v /var/run/docker.sock:/var/run/docker.sock:ro -p 127.0.0.1:2375:2375 tecnativa/docker-socket-proxy:v0.4.1
```

No `.env`: `SYSTEM_MONITOR_DOCKER_HOST=tcp://127.0.0.1:2375`.

## Vários projetos na mesma VPS
- CPU, memória, disco e rede são da VPS inteira, ou seja, somam todos os projetos.
- A aba Containers lista os containers de todos os projetos, com filtro por projeto (rótulo do Docker Compose).
  Para mostrar só os deste sistema, defina `SYSTEM_MONITOR_DOCKER_FILTER` com o prefixo dos nomes dos containers.
- O deploy sobe só `app`, `queue`, `scheduler` e `docker-proxy`. Ele não usa `--remove-orphans`, que apagaria
  containers de outro projeto com o mesmo nome de compose, e não reinicia o proxy HTTPS das portas 80/443.
