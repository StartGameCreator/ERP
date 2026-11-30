#!/usr/bin/env bash
# Para a aplicação em Docker. Os dados (volumes) são MANTIDOS.
#   bash scripts/docker-parar.sh          -> para API, fila, agendador e front-end (mantém PostgreSQL/Redis/RabbitMQ)
#   bash scripts/docker-parar.sh --tudo   -> para também a infraestrutura
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"; cd "$ROOT"
export HOST_UID="$(id -u)" HOST_GID="$(id -g)"
DC=(docker compose -f docker-compose.yml -f docker-compose.app.yml)
"${DC[@]}" stop web scheduler queue api
if [ "${1:-}" = "--tudo" ]; then "${DC[@]}" stop; fi
echo "Parado (volumes mantidos)."
