#!/bin/bash
# Prepara o container do back-end. Só o serviço "api" instala dependências e migra
# (ERP_BOOTSTRAP=1); fila e agendador esperam a API ficar saudável.
set -euo pipefail
cd /app
export HOME=/tmp COMPOSER_HOME=/tmp/composer

if [ ! -f artisan ]; then echo "ERRO: artisan nao encontrado em /app (volume do projeto nao montado)."; exit 1; fi
if [ -z "${APP_KEY:-}" ]; then
  echo "ERRO: APP_KEY vazia no .env. Rode antes: bash scripts/04-preparar-ambiente.sh"; exit 1
fi

if [ "${ERP_BOOTSTRAP:-0}" = "1" ]; then
  lock="$(md5sum composer.lock | cut -d' ' -f1)"
  if [ ! -f vendor/autoload.php ] || [ "$(cat vendor/.lockhash 2>/dev/null || true)" != "$lock" ]; then
    echo "[erp] composer install..."
    composer install --no-interaction --prefer-dist
    echo "$lock" > vendor/.lockhash
  fi
fi
mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache storage/app/public
# Arquivos públicos (logotipos das marcas). Link relativo: vale no host e no contêiner.
[ -e public/storage ] || ln -s ../storage/app/public public/storage
php artisan config:clear >/dev/null

if [ "${ERP_BOOTSTRAP:-0}" = "1" ]; then
  echo "[erp] migrations..."
  php artisan migrate --database=pgsql_owner --force --no-interaction
  # Papel restrito do banco (RLS): criado/atualizado se DB_APP_USERNAME estiver no .env.
  if [ -n "${DB_APP_USERNAME:-}" ]; then php artisan erp:db:app-role --no-interaction; fi
fi
exec "$@"
