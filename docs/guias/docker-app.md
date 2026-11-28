# Aplicação em Docker (API 8003 · Front-end 5174)

Modo de desenvolvimento em contêineres. Convive com o modo "direto na máquina" (API 8001 · front 5173): os dois usam o mesmo banco.

| Serviço   | Contêiner     | Endereço                         |
|-----------|---------------|----------------------------------|
| Front-end | `erp_web`     | http://localhost:5174            |
| API       | `erp_api`     | http://localhost:8003            |
| Fila      | `erp_queue`   | usa `QUEUE_CONNECTION` do `.env` |
| Agendador | `erp_scheduler` | `schedule:work`                |
| PostgreSQL 17 / Redis / RabbitMQ | `erp_postgres` `erp_redis` `erp_rabbitmq` | somente 127.0.0.1 |

## Uso
```
bash scripts/04-preparar-ambiente.sh   # uma vez (cria .env, banco de testes, etc.)
bash scripts/docker-subir.sh           # sobe tudo   (--rebuild reconstrói as imagens)
bash scripts/docker-parar.sh           # para a aplicação (--tudo para também a infraestrutura)
```
Comandos dentro do contêiner:
```
docker compose -f docker-compose.yml -f docker-compose.app.yml exec api php artisan test
docker compose -f docker-compose.yml -f docker-compose.app.yml exec api php artisan erp:create-admin seu@email.com
docker compose -f docker-compose.yml -f docker-compose.app.yml exec web npm test
```
## Como funciona
- O código do projeto é montado por volume: editar no disco atualiza na hora. `vendor/` e `node_modules/` ficam em volumes nomeados do Docker.
- O `.env` é o mesmo da raiz; o `docker-compose.app.yml` sobrescreve só o que muda dentro da rede Docker (hosts `postgres`, `redis`, `rabbitmq`, URLs 8003/5174, domínio do Sanctum).
- O navegador fala só com `localhost:5174`; o Vite repassa `/api` e `/sanctum` para `api:8003` (mesma origem, cookies do Sanctum funcionam).
- Contêineres rodam com o seu UID/GID, então os arquivos criados (storage, logs) não ficam como root.
- Isto é ambiente de DESENVOLVIMENTO (servidor embutido do PHP + Vite; não usar `artisan serve` no contêiner: ele descarta as variáveis do Docker e relê o `.env` do host). A imagem de produção (nginx + php-fpm, sem volumes) fica para a fase de deploy.
