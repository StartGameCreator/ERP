#!/bin/sh
# Instala o painel "Saúde do sistema" em /srv/erp (cópia sem Git). Não reinicia Caddy, Postgres nem Redis.
set -eu
DIR=${DIR:-/srv/erp}
SHA=4d985a6a2e211c50658282fb30b98197c4889e7a
P="ERP-$SHA"
cd "$DIR"

echo "1/5 Conferindo se os arquivos que serão alterados estão na versão esperada..."
ok=1
while read -r hash file; do
  [ "$(sha256sum "$file" | cut -c1-16)" = "$hash" ] || { echo "  DIFERENTE: $file (foi alterado no servidor)"; ok=0; }
done <<LIST
12cf88f6ff3087b1 routes/api.php
6b99cceb2691ff18 database/seeders/RolesAndPermissionsSeeder.php
8a1d33f31db8c5dc frontend/src/components/layout/nav.ts
4bcf5a1bd0f44c43 frontend/src/router.tsx
LIST
[ "$ok" = 1 ] || { echo "Parei sem mudar nada. Mande esta saída para o Claude."; exit 1; }

BACKUP=/root/erp-antes-painel-$(date +%Y%m%d-%H%M%S).tgz
echo "2/5 Backup dos arquivos alterados em $BACKUP"
tar czf "$BACKUP" routes/api.php database/seeders/RolesAndPermissionsSeeder.php frontend/src/components/layout/nav.ts frontend/src/router.tsx

echo "3/5 Baixando e extraindo só os arquivos do painel..."
TMP=$(mktemp -d)
curl -fsSL "https://codeload.github.com/StartGameCreator/ERP/tar.gz/$SHA" -o "$TMP/p.tgz"
tar -xzf "$TMP/p.tgz" -C "$TMP"
for f in app/Modules/System config/system_monitor.php docker-compose.monitor.yml \
         frontend/src/features/system frontend/src/pages/SystemHealthPage.tsx frontend/src/pages/SystemHealthPage.test.tsx \
         tests/Feature/System tests/Unit/System \
         routes/api.php database/seeders/RolesAndPermissionsSeeder.php frontend/src/components/layout/nav.ts frontend/src/router.tsx; do
  mkdir -p "$(dirname "$f")"
  cp -a "$TMP/$P/$f" "$(dirname "$f")/"
done
rm -rf "$TMP"

C="docker compose --env-file .env -f docker-compose.production.yml -f docker-compose.proxy.yml -f docker-compose.monitor.yml"
echo "4/5 Construindo a imagem e rodando migrações/permissões..."
$C build app
$C --profile migrate run --rm migrate
echo "5/5 Subindo só app, queue, scheduler e docker-proxy..."
$C up -d app queue scheduler docker-proxy
sleep 15
curl -fsS http://127.0.0.1:8080/api/v1/health && echo
echo "Pronto. Backup: $BACKUP"
