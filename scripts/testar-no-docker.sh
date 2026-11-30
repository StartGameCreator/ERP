#!/usr/bin/env bash
# Roda a suíte do back-end DENTRO do contêiner erp_api (que tem as extensões soap e gd exigidas pela NF-e).
#
# Dentro do contêiner, as variáveis do .env são variáveis de ambiente REAIS e vencem o phpunit.xml
# (que apontaria para o banco de teste, cache em memória etc.). Por isso este script reaplica, com -e,
# todas as variáveis do bloco <php> do phpunit.xml, e devolve URL/sessão/Sanctum aos valores do host.
# A suíte ainda tem a trava em tests/TestCase.php: só roda num banco cujo nome termina em "_test".
#
# Uso: bash scripts/testar-no-docker.sh [argumentos do artisan test, ex.: tests/Feature/Fiscal --filter=nfe]
set -euo pipefail
cd "$(dirname "$0")/.."

envs=()
while IFS= read -r pair; do
  envs+=(-e "$pair")
done < <(grep -oE '<env name="[A-Z_]+" value="[^"]*"' phpunit.xml | sed -E 's/<env name="([A-Z_]+)" value="([^"]*)"/\1=\2/')

exec docker exec "${envs[@]}" -e DB_APP_PASSWORD= \
  -e APP_URL=http://localhost:8001 -e FRONTEND_URL=http://localhost:5173 -e SESSION_DOMAIN=localhost \
  -e SANCTUM_STATEFUL_DOMAINS=localhost:5173,127.0.0.1:5173 \
  erp_api php artisan test --compact "$@"
