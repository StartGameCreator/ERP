# Infraestrutura de desenvolvimento

Serviços (docker-compose.yml na raiz): PostgreSQL 17, Redis 7, RabbitMQ 4 (com painel).

| Serviço | Porta (somente 127.0.0.1) |
|---|---|
| PostgreSQL | 5432 |
| Redis | 6379 |
| RabbitMQ AMQP | 5672 |
| RabbitMQ painel | 15672 |

## Comandos
```bash
docker compose up -d        # subir
docker compose ps           # status e saúde
docker compose logs -f postgres
docker compose down         # parar (MANTÉM os dados)
```
**Destrutivo:** `docker compose down -v` apaga os volumes (todos os dados). Não usar sem aprovação.

## Segurança
- Portas ligadas só em loopback. Para abrir o painel do RabbitMQ de outra máquina, use túnel SSH:
  `ssh -L 15672:127.0.0.1:15672 usuario@servidor`
- Senhas em `.env` (ignorado pelo Git), geradas aleatoriamente pelo script 02.
- Rede `erp_net` própria; volumes persistentes nomeados.

## Pendência para a Fase 3 (multi-tenancy)
Criar uma role de aplicação sem superusuário e sem BYPASSRLS, para que o RLS seja efetivo.
