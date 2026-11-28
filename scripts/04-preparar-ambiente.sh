#!/usr/bin/env bash
# PREPARA O AMBIENTE DE DESENVOLVIMENTO (idempotente; pode rodar mais de uma vez).
# Uso:  cd ~/erp && bash scripts/04-preparar-ambiente.sh
#
# Faz: confere ferramentas -> cria/completa o .env (senhas aleatorias, nada fixo no codigo)
#      -> composer install -> chave do app -> Docker (PostgreSQL 17, Redis, RabbitMQ)
#      -> banco de testes erp_test -> migrations -> seeder de permissoes -> npm install.
# NAO apaga nada, NAO sobrescreve valores que voce ja tem no .env.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"; cd "$ROOT"
[ -f artisan ] || { echo "ERRO: rode dentro do projeto (arquivo artisan nao encontrado)."; exit 1; }

echo "== 1/8 Ferramentas =="
falta=0
for c in php composer node npm docker openssl git; do
  command -v "$c" >/dev/null 2>&1 && echo "ok  $c" || { echo "FALTA $c"; falta=1; }
done
docker compose version >/dev/null 2>&1 && echo "ok  docker compose" || { echo "FALTA docker compose"; falta=1; }
docker info >/dev/null 2>&1 || { echo "ERRO: o Docker nao responde (servico parado ou usuario fora do grupo 'docker')."; falta=1; }
[ "$falta" = 0 ] || { echo "Resolva o que faltou (veja scripts/01-instalar-pacotes.sh) e rode de novo."; exit 1; }

php -r 'exit(version_compare(PHP_VERSION,"8.3.0",">=")?0:1);' || { echo "ERRO: PHP >= 8.3 e necessario (recomendado 8.4)."; exit 1; }
ext_falta=()
for e in pdo_pgsql redis sockets mbstring bcmath intl xml zip curl; do
  php -m | grep -qix "$e" || ext_falta+=("$e")
done
if [ ${#ext_falta[@]} -gt 0 ]; then
  echo "ERRO: extensoes PHP ausentes: ${ext_falta[*]}"
  echo "Instale (Debian 13):  sudo apt install php8.4-pgsql php8.4-redis php8.4-mbstring php8.4-bcmath php8.4-intl php8.4-xml php8.4-zip php8.4-curl"
  echo "('sockets' vem no php8.4-common; e exigida pelo driver do RabbitMQ.)"
  exit 1
fi
node -e 'const [a,b]=process.versions.node.split(".").map(Number);process.exit((a>22||(a===22&&b>=12))?0:1)' \
  || echo "AVISO: Node $(node -v). O Vitest 5 pede Node >= 22 (use nvm: nvm install 26)."

echo "== 2/8 Arquivo .env =="
getv() { grep -E "^$1=" .env 2>/dev/null | head -1 | cut -d= -f2- || true; }
setv() { if grep -qE "^$1=" .env; then sed -i "s|^$1=.*|$1=$2|" .env; else echo "$1=$2" >> .env; fi; }
vazio() { case "$1" in ""|null|NULL|TROCAR_ME) return 0;; *) return 1;; esac; }
# ensure CHAVE PADRAO  -> so grava se ausente/vazia/"TROCAR_ME"; PADRAO=RANDOM gera senha
ensure() {
  local cur; cur="$(getv "$1")"
  if vazio "$cur"; then
    if [ "$2" = "RANDOM" ]; then setv "$1" "$(openssl rand -hex 16)"; else setv "$1" "$2"; fi
  fi
}
if [ -f .env ]; then
  cp .env ".env.bak-$(date +%Y%m%d-%H%M%S)"; echo ".env existente: sera apenas completado (backup criado)."
else
  [ -f .env.example ] && cp .env.example .env || touch .env
  echo ".env criado."
fi
chmod 600 .env
ensure APP_NAME '"Lojas da Quebrada"';   ensure APP_ENV local;   ensure APP_DEBUG true
ensure APP_URL http://localhost:8001
ensure APP_LOCALE pt_BR; ensure APP_FALLBACK_LOCALE en; ensure APP_FAKER_LOCALE pt_BR
ensure LOG_CHANNEL stack; ensure LOG_LEVEL debug
ensure BCRYPT_ROUNDS 12
# infraestrutura (o docker compose le estas mesmas variaveis)
ensure DB_DATABASE erp_dev; ensure DB_USERNAME erp_user; ensure DB_PASSWORD RANDOM; ensure DB_PORT 5432
# papel restrito da aplicacao (sem superusuario, sujeito ao RLS da Fase 3)
ensure DB_APP_USERNAME erp_app; ensure DB_APP_PASSWORD RANDOM
ensure REDIS_PASSWORD RANDOM; ensure REDIS_PORT 6379
ensure RABBITMQ_USER erp_mq; ensure RABBITMQ_PASSWORD RANDOM; ensure RABBITMQ_VHOST erp
ensure RABBITMQ_PORT 5672; ensure RABBITMQ_MANAGEMENT_PORT 15672; ensure RABBITMQ_HOST 127.0.0.1
# Laravel
ensure DB_CONNECTION pgsql; ensure DB_HOST 127.0.0.1
ensure REDIS_CLIENT phpredis; ensure REDIS_HOST 127.0.0.1
ensure CACHE_STORE redis; ensure SESSION_DRIVER redis; ensure QUEUE_CONNECTION redis
ensure SESSION_DOMAIN localhost
ensure SANCTUM_STATEFUL_DOMAINS "localhost:5173,127.0.0.1:5173"
ensure FRONTEND_URL http://localhost:5173
ensure MAIL_MAILER log
# valores com espaco precisam de aspas no .env (corrige um APP_NAME criado sem elas)
sed -i -E 's/^(APP_NAME)=([^"].*[[:space:]].*)$/\1="\2"/' .env
grep -qE '^APP_KEY=' .env || echo 'APP_KEY=' >> .env
DB_DATABASE="$(getv DB_DATABASE)"; DB_USERNAME="$(getv DB_USERNAME)"
echo "Senhas aleatorias geradas/mantidas em .env (arquivo ignorado pelo Git)."

echo "== 3/8 Dependencias PHP (composer install) =="
composer install --no-interaction
vazio "$(getv APP_KEY)" && php artisan key:generate --force --no-interaction

echo "== 4/8 Docker (PostgreSQL 17, Redis, RabbitMQ) =="
docker compose up -d
for i in $(seq 1 30); do
  [ "$(docker compose ps --format '{{.Health}}' postgres redis rabbitmq | grep -vc '^healthy$')" -eq 0 ] && break
  sleep 5
done
docker compose ps --format '{{.Name}} {{.Health}}' postgres redis rabbitmq
[ "$(docker compose ps --format '{{.Health}}' postgres redis rabbitmq | grep -vc '^healthy$')" -eq 0 ] || { echo "ERRO: algum servico nao ficou saudavel. Veja: docker compose logs"; exit 1; }

echo "== 5/8 Banco de testes (erp_test) =="
if docker compose exec -T postgres psql -U "$DB_USERNAME" -d "$DB_DATABASE" -tAc "SELECT 1 FROM pg_database WHERE datname='erp_test'" | grep -q 1; then
  echo "erp_test ja existe."
else
  docker compose exec -T postgres psql -U "$DB_USERNAME" -d "$DB_DATABASE" -c "CREATE DATABASE erp_test" && echo "erp_test criado."
fi

echo "== 6/8 Migrations e permissoes =="
php artisan config:clear >/dev/null
php artisan migrate --database=pgsql_owner --force --no-interaction
php artisan db:seed --database=pgsql_owner --class=RolesAndPermissionsSeeder --force --no-interaction
php artisan erp:db:app-role --no-interaction
# arquivos publicos (logotipos das marcas); link relativo vale no host e no Docker
mkdir -p storage/app/public; [ -e public/storage ] || ln -s ../storage/app/public public/storage

echo "== 7/8 Dependencias do front-end =="
if node -e 'const [a,b]=process.versions.node.split(".").map(Number);process.exit((a>22||(a===22&&b>=12))?0:1)'; then
  ( cd frontend && npm install )
else
  echo "PULADO: Node $(node -v) no host e antigo. O front-end roda no Docker (Node 24): bash scripts/docker-subir.sh"
fi

echo "== 8/8 Conferencia =="
php artisan --version
php artisan about --only=environment 2>/dev/null | head -n 12 || true
echo
echo "AMBIENTE PRONTO. Proximos passos:"
echo "  1) php artisan erp:create-admin seu@email.com --name='Seu Nome'   (pede a senha, oculta)"
echo "  2) bash ~/fase2c/apply.sh                                          (aplica o pacote 2C e roda os testes)"
