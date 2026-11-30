#!/usr/bin/env bash
# Para API e Frontend. Docker so e parado com: bash scripts/parar.sh --docker (dados sao MANTIDOS).
ROOT="$(cd "$(dirname "$0")/.." && pwd)"; cd "$ROOT"
for n in api web queue sched; do
  if [ -f .run/$n.pid ]; then
    pid="$(cat .run/$n.pid)"
    pkill -P "$pid" 2>/dev/null; kill "$pid" 2>/dev/null && echo "$n parado."
    rm -f .run/$n.pid
  fi
done
[ "${1:-}" = "--docker" ] && docker compose stop && echo "Docker parado (volumes mantidos)."
echo "Pronto."
