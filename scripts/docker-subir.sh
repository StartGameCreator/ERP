#!/usr/bin/env bash
# Sobe tudo em Docker: PostgreSQL, Redis, RabbitMQ + API (8003) + fila + agendador + front-end (5174).
# Uso: bash scripts/docker-subir.sh [--rebuild]
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"; cd "$ROOT"
[ -f .env ] || { echo "ERRO: .env nao existe. Rode antes: bash scripts/04-preparar-ambiente.sh"; exit 1; }
grep -qE '^APP_KEY=.+' .env || { echo "ERRO: APP_KEY vazia no .env. Rode antes: bash scripts/04-preparar-ambiente.sh"; exit 1; }
export HOST_UID="$(id -u)" HOST_GID="$(id -g)"
DC=(docker compose -f docker-compose.yml -f docker-compose.app.yml)

for p in 8003 5174; do
  if ss -tln 2>/dev/null | grep -q "127.0.0.1:$p "; then
    docker ps --format '{{.Names}} {{.Ports}}' | grep -q ":$p->" || { echo "ERRO: a porta $p esta ocupada por outro processo."; ss -tlnp | grep ":$p "; exit 1; }
  fi
done

build=(); [ "${1:-}" = "--rebuild" ] && build=(--build --force-recreate)
echo "== Subindo (a primeira vez baixa imagens e instala dependencias: pode levar varios minutos) =="
"${DC[@]}" up -d --build "${build[@]}"

echo "== Aguardando a API ficar saudavel =="
for i in $(seq 1 60); do
  s="$(docker inspect -f '{{.State.Health.Status}}' erp_api 2>/dev/null || echo starting)"
  [ "$s" = healthy ] && break
  [ "$s" = unhealthy ] && { echo "API nao ficou saudavel. Veja: docker compose -f docker-compose.yml -f docker-compose.app.yml logs api"; exit 1; }
  sleep 5
done
"${DC[@]}" ps --format 'table {{.Name}}\t{{.Status}}\t{{.Ports}}'
echo
curl -s -o /dev/null -w "API  http://localhost:8003/up  -> HTTP %{http_code}\n" http://127.0.0.1:8003/up || true
sleep 3
curl -s -o /dev/null -w "Web  http://localhost:5174     -> HTTP %{http_code}\n" http://127.0.0.1:5174 || echo "Web ainda iniciando (npm install): veja 'docker logs -f erp_web'"
echo
echo "Abra: http://localhost:5174   |  RabbitMQ: http://localhost:15672"
echo "Logs: docker compose -f docker-compose.yml -f docker-compose.app.yml logs -f api web queue"
echo "Parar: bash scripts/docker-parar.sh"
