#!/usr/bin/env bash
# Inicia o projeto: Docker (Postgres/Redis/RabbitMQ) + API Laravel na porta 8001 + Vite (5173).
set -u
ROOT="$(cd "$(dirname "$0")/.." && pwd)"; cd "$ROOT"
PORT=8001
mkdir -p .run
if [ -f artisan ]; then BACKEND="."; else BACKEND="backend"; fi

[ -f "$BACKEND/artisan" ] || { echo "ERRO: backend nao existe. Rode antes: bash scripts/02-criar-projeto.sh"; exit 1; }

# Garante que tudo aponta para 8001 (idempotente)
sed -i 's|^APP_URL=.*|APP_URL=http://localhost:8001|' "$BACKEND/.env"
[ -f frontend/vite.config.ts ] && sed -i 's/8000/8001/g' frontend/vite.config.ts

porta_em_uso() { ss -tln 2>/dev/null | grep -q ":$1 "; }

echo "[1/3] Docker..."
docker compose up -d || { echo "ERRO ao subir o Docker (o servico esta ativo? usuario no grupo docker?)"; exit 1; }
for i in $(seq 1 24); do
  [ "$(docker compose ps --format '{{.Health}}' postgres redis rabbitmq | grep -vc '^healthy$')" -eq 0 ] && break; sleep 5
done

echo "[2/3] API Laravel em http://localhost:$PORT ..."
if [ -f .run/api.pid ] && kill -0 "$(cat .run/api.pid)" 2>/dev/null; then
  echo "API ja esta rodando."
elif porta_em_uso $PORT; then
  echo "ERRO: porta $PORT ocupada por outro processo:"; ss -tlnp | grep ":$PORT "; exit 1
else
  (cd "$BACKEND" && php artisan migrate --database=pgsql_owner --force --no-interaction >/dev/null) \
    || { echo "ERRO nas migrations (rode: php artisan migrate --database=pgsql_owner)"; exit 1; }
  nohup bash -c "cd $BACKEND && exec php artisan serve --host=127.0.0.1 --port=$PORT" > .run/api.log 2>&1 &
  echo $! > .run/api.pid
fi

echo "[3/3] Frontend (Vite) em http://localhost:5173 ..."
if [ -f frontend/package.json ]; then
  if [ -f .run/web.pid ] && kill -0 "$(cat .run/web.pid)" 2>/dev/null; then
    echo "Frontend ja esta rodando."
  else
    [ -d frontend/node_modules ] || (cd frontend && npm install)
    nohup bash -c "cd frontend && exec npm run dev" > .run/web.log 2>&1 &
    echo $! > .run/web.pid
  fi
fi

echo "[worker] Fila (RabbitMQ) e agendador..."
if [ -f .run/queue.pid ] && kill -0 "$(cat .run/queue.pid)" 2>/dev/null; then
  echo "Worker ja esta rodando."
else
  nohup bash -c "cd $BACKEND && exec php artisan queue:work rabbitmq --tries=3 --sleep=1 --max-time=3600" > .run/queue.log 2>&1 &
  echo $! > .run/queue.pid
fi
if [ -f .run/sched.pid ] && kill -0 "$(cat .run/sched.pid)" 2>/dev/null; then
  echo "Agendador ja esta rodando."
else
  nohup bash -c "cd $BACKEND && exec php artisan schedule:work" > .run/scheduler.log 2>&1 &
  echo $! > .run/sched.pid
fi

sleep 30
echo
echo "================ STATUS ================"
curl -s -o /dev/null -w "API  http://localhost:$PORT      -> HTTP %{http_code}\n" "http://127.0.0.1:$PORT" || echo "API nao respondeu (veja .run/api.log)"
curl -s -o /dev/null -w "Web  http://localhost:5173      -> HTTP %{http_code}\n" "http://127.0.0.1:5173" || echo "Web nao respondeu (veja .run/web.log)"
echo "RabbitMQ painel: http://localhost:15672  (usuario/senha no arquivo .env)"
echo "Worker: $( [ -f .run/queue.pid ] && kill -0 "$(cat .run/queue.pid)" 2>/dev/null && echo rodando || echo PARADO )  | Logs: .run/queue.log .run/scheduler.log"
echo "Logs: .run/api.log  .run/web.log   |  Parar: bash scripts/parar.sh"
