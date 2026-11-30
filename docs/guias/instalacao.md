# Guia de instalação (ambiente local)

Para quem vai rodar o ERP numa máquina de desenvolvimento ou de demonstração. Para produção, veja
[implantacao.md](implantacao.md).

## Requisitos

- Linux (testado no Debian 13) ou macOS com **Docker** e Docker Compose v2.
- Git.
- Só para rodar fora do Docker:
  - PHP 8.4 com `pgsql`, `intl`, `bcmath`, `gd`, `soap`, `zip`;
  - Composer 2;
  - Node 24.
- Portas livres em 127.0.0.1:

  | Porta | Serviço |
  |---|---|
  | 5174 | front-end |
  | 8003 | API |
  | 5433 | PostgreSQL |
  | 6380 | Redis |
  | 5672 e 15672 | RabbitMQ |

## Passo a passo

```bash
git clone <repositório> erp && cd erp
bash scripts/04-preparar-ambiente.sh   # cria o .env e a APP_KEY, o banco de testes, as migrations, as permissões e o papel restrito do banco
bash scripts/docker-subir.sh           # sobe PostgreSQL, Redis, RabbitMQ, API, fila, agendador e front-end
```

Crie o administrador da plataforma (a senha é pedida sem aparecer na tela):

```bash
docker compose -f docker-compose.yml -f docker-compose.app.yml exec api php artisan erp:create-admin voce@empresa.com --name="Seu Nome"
```

Acesse **http://localhost:5174** e entre com esse e-mail. Para chegar à primeira venda (revendedor → plano →
empresa → módulos → PDV), siga [primeiros-passos.md](primeiros-passos.md).

## Conferir

```bash
curl -s http://localhost:8003/api/v1/health      # {"success":true,…"status":"ok"}
docker compose -f docker-compose.yml -f docker-compose.app.yml exec api php artisan erp:secrets:check
```

## Parar e ligar de novo

```bash
bash scripts/docker-parar.sh            # para a aplicação (--tudo para também banco, Redis e RabbitMQ)
bash scripts/docker-subir.sh            # liga de novo (--rebuild reconstrói as imagens)
```

Os dados ficam nos volumes do Docker. **Nunca** use `docker compose down -v`: isso apaga o banco.

## Problemas comuns

| Sintoma | Causa e solução |
|---|---|
| "Unable to locate file in Vite manifest" | Front-end parado: `bash scripts/docker-subir.sh`. |
| Erro 126 ao subir os contêineres | Scripts sem permissão de execução (arquivos copiados de zip/pen drive): `chmod +x scripts/*.sh docker/*.sh`. |
| A API não acha o banco (127.0.0.1) | Não rode `artisan serve` dentro do contêiner; use o `docker-subir.sh`. |
| Código novo da fila/agendador não vale | `docker restart erp_queue erp_scheduler`. |
| Emissão de NF-e/NFC-e falha | Falta o certificado A1 e o CSC da filial (Fiscal → Emissor). |
