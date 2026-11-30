#!/usr/bin/env bash
# FASE 1 - ETAPAS 3, 4 e 5 (modo "Laravel ja existente").
# Roda DENTRO da pasta do projeto (ex.: /mnt/c/ERP). Nao copia nem apaga arquivos.
# Detecta o Laravel na raiz (./artisan) ou em backend/.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"; cd "$ROOT"

need() { command -v "$1" >/dev/null 2>&1 || { echo "ERRO: '$1' nao encontrado. Rode o script 01 primeiro."; exit 1; }; }
for c in php composer node npm git docker openssl; do need "$c"; done
docker compose version >/dev/null 2>&1 || { echo "ERRO: 'docker compose' indisponivel (Docker Desktop aberto? WSL Integration ativa?)."; exit 1; }

if   [ -f artisan ];         then BACKEND="."
elif [ -f backend/artisan ]; then BACKEND="backend"
else BACKEND="backend"; fi
echo "Projeto: $ROOT | Laravel em: $BACKEND"

ENVF="$BACKEND/.env"
getv() { grep -E "^$2=" "$1" 2>/dev/null | head -1 | cut -d= -f2- || true; }
setv() { # arquivo chave valor
  if grep -qE "^$2=" "$1"; then sed -i "s|^$2=.*|$2=$3|" "$1"; else echo "$2=$3" >> "$1"; fi
}

echo "== Backend Laravel =="
if [ ! -f "$BACKEND/artisan" ]; then
  composer create-project laravel/laravel backend --no-interaction
fi
if [ -f "$BACKEND/composer.lock" ]; then ( cd "$BACKEND" && composer install --no-interaction ); fi
( cd "$BACKEND" && php artisan --version )
[ -f "$ENVF" ] || { cp "$BACKEND/.env.example" "$ENVF"; ( cd "$BACKEND" && php artisan key:generate --no-interaction ); }

echo "== Credenciais de desenvolvimento (backup do .env antes) =="
cp "$ENVF" "$ENVF.bak-$(date +%Y%m%d-%H%M%S)"
INFRA=".env"                      # o docker compose le o .env da raiz
[ -f "$INFRA" ] || touch "$INFRA"
[ "$INFRA" = "$ENVF" ] || cp "$INFRA" "$INFRA.bak-$(date +%Y%m%d-%H%M%S)" 2>/dev/null || true
ensure() { # chave padrao (gera senha aleatoria se padrao=RANDOM; so preenche se ausente/vazio)
  local cur; cur="$(getv "$INFRA" "$1")"
  if [ -z "$cur" ]; then
    [ "$2" = "RANDOM" ] && v="$(openssl rand -hex 16)" || v="$2"
    setv "$INFRA" "$1" "$v"
  fi
}
ensure DB_DATABASE erp_dev;  ensure DB_USERNAME erp_user; ensure DB_PASSWORD RANDOM; ensure DB_PORT 5432
ensure REDIS_PASSWORD RANDOM; ensure REDIS_PORT 6379
ensure RABBITMQ_USER erp_mq; ensure RABBITMQ_PASSWORD RANDOM; ensure RABBITMQ_VHOST erp
ensure RABBITMQ_PORT 5672;   ensure RABBITMQ_MANAGEMENT_PORT 15672
chmod 600 "$INFRA" 2>/dev/null || true
set -a; . "./$INFRA"; set +a

echo "== Configurando Laravel: PostgreSQL, Redis, Sanctum SPA =="
E="$ENVF"
setv "$E" APP_URL http://localhost:8001
setv "$E" DB_CONNECTION pgsql
setv "$E" DB_HOST 127.0.0.1
setv "$E" DB_PORT "$DB_PORT"
setv "$E" DB_DATABASE "$DB_DATABASE"
setv "$E" DB_USERNAME "$DB_USERNAME"
setv "$E" DB_PASSWORD "$DB_PASSWORD"
setv "$E" REDIS_CLIENT phpredis
setv "$E" REDIS_HOST 127.0.0.1
setv "$E" REDIS_PASSWORD "$REDIS_PASSWORD"
setv "$E" REDIS_PORT "$REDIS_PORT"
setv "$E" CACHE_STORE redis
setv "$E" QUEUE_CONNECTION redis
setv "$E" SESSION_DRIVER redis
setv "$E" SESSION_DOMAIN localhost
setv "$E" SANCTUM_STATEFUL_DOMAINS localhost:5173,127.0.0.1:5173
setv "$E" FRONTEND_URL http://localhost:5173
setv "$E" RABBITMQ_HOST 127.0.0.1

echo "== Subindo Docker (PostgreSQL 17, Redis, RabbitMQ) =="
docker compose up -d
for i in $(seq 1 24); do
  [ "$(docker compose ps --format '{{.Health}}' postgres redis rabbitmq | grep -vc '^healthy$')" -eq 0 ] && break; sleep 5
done
docker compose ps

cd "$BACKEND"
echo "== Sanctum =="
if ! grep -q '"laravel/sanctum"' composer.json || [ ! -f routes/api.php ]; then
  php artisan install:api --no-interaction || echo "AVISO: install:api falhou; veja a saida."
else
  echo "Sanctum e routes/api.php ja presentes."
fi
if ! grep -q 'statefulApi' bootstrap/app.php; then
  sed -i '/->withMiddleware(/a\        $middleware->statefulApi();' bootstrap/app.php
  echo "statefulApi() adicionado em bootstrap/app.php"
fi

echo "== CORS =="
[ -f config/cors.php ] || php artisan config:publish cors --no-interaction || true
if [ -f config/cors.php ]; then
  sed -i "s#'allowed_origins' => \[.*\]#'allowed_origins' => [env('FRONTEND_URL', 'http://localhost:5173')]#" config/cors.php
  sed -i "s#'supports_credentials' => false#'supports_credentials' => true#" config/cors.php
  sed -i "s#'paths' => \[.*\]#'paths' => ['api/*', 'sanctum/csrf-cookie', 'login', 'logout']#" config/cors.php
  grep -E "paths|allowed_origins|supports_credentials" config/cors.php
fi

echo "== Migrations (PostgreSQL) =="
php artisan migrate --force --no-interaction
cd "$ROOT"

echo "== Frontend React + TypeScript + Vite (pasta frontend/) =="
if [ -f frontend/package.json ]; then
  echo "frontend/ ja existe: pulando criacao."
else
  npm create vite@latest frontend -- --template react-ts --no-interactive || npm create vite@latest frontend -- --template react-ts
fi
cat > frontend/vite.config.ts <<'TXT'
import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'

// Dev: proxy para o Laravel (mesma origem => cookies do Sanctum funcionam)
export default defineConfig({
  plugins: [react()],
  server: {
    host: '127.0.0.1',
    port: 5173,
    proxy: {
      '/api': { target: 'http://127.0.0.1:8001', changeOrigin: false },
      '/sanctum': { target: 'http://127.0.0.1:8001', changeOrigin: false },
    },
  },
})
TXT
( cd frontend && npm install && npm run build )

echo "== .gitignore (acrescenta so o que faltar) =="
for l in ".run/" "diagnostico.txt" "relatorio-fase1.txt" "*.bak-*" "*.pem" "*.pfx" "*.p12" "/frontend/node_modules/" "/frontend/dist/" "erp-fase1.zip"; do
  grep -qxF "$l" .gitignore 2>/dev/null || echo "$l" >> .gitignore
done

echo "== Git =="
if [ ! -d .git ]; then
  git init -b main
  git add -A
  git -c user.name="${GIT_AUTHOR_NAME:-dev}" -c user.email="${GIT_AUTHOR_EMAIL:-dev@localhost}" commit -m "chore: fase 1 - ambiente, infraestrutura e esqueleto do projeto" || true
  git ls-files | grep -E '(^|/)\.env$' && echo "!!! .env FOI VERSIONADO !!!" || echo "OK: nenhum .env no Git."
else
  echo ".git ja existe: nao reinicializado."
fi
echo "Pronto. Proximo: bash scripts/iniciar.sh   e depois   bash scripts/03-validar.sh"
