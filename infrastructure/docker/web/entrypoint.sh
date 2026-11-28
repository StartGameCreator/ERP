#!/bin/sh
set -e
cd /app
export HOME=/tmp npm_config_cache=/tmp/.npm
[ -f package.json ] || { echo "ERRO: package.json nao encontrado em /app (volume do front-end nao montado)."; exit 1; }
echo "[erp-web] npm install..."
npm install --no-audit --no-fund
exec "$@"
