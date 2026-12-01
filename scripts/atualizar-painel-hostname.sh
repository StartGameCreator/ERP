#!/bin/sh
# Atualiza o painel em /srv/erp (cópia sem Git): nome real da VPS e memória do Redis formatada.
# Não reinicia Caddy, Postgres nem Redis (o Caddy atende também o lojasdaquebrada).
set -eu
DIR=${DIR:-/srv/erp}
SHA=3662460fd97c669d54b8c7347c5441f304867f53
P="ERP-$SHA"
cd "$DIR"
FILES="app/Modules/System/Services/HostMetrics.php app/Modules/System/Services/ServiceChecks.php config/system_monitor.php docker-compose.monitor.yml tests/Feature/System/SystemHealthTest.php"

echo "1/4 Conferindo se os arquivos que serão alterados estão na versão esperada..."
ok=1
while read -r hash file; do
  [ "$(sha256sum "$file" | cut -c1-16)" = "$hash" ] || { echo "  DIFERENTE: $file (foi alterado no servidor)"; ok=0; }
done <<LIST
2b0610b4a34799de app/Modules/System/Services/HostMetrics.php
c4fd3f76d8651543 app/Modules/System/Services/ServiceChecks.php
ccd19fb8515f9f2f config/system_monitor.php
3fc27aea77e1733f docker-compose.monitor.yml
66d392f4600ffb23 tests/Feature/System/SystemHealthTest.php
LIST
[ "$ok" = 1 ] || { echo "Parei sem mudar nada. Mande esta saída para o Claude."; exit 1; }

BACKUP=/root/erp-antes-hostname-$(date +%Y%m%d-%H%M%S).tgz
echo "2/4 Backup em $BACKUP"
tar czf "$BACKUP" $FILES

echo "3/4 Baixando os arquivos novos..."
TMP=$(mktemp -d)
curl -fsSL "https://codeload.github.com/StartGameCreator/ERP/tar.gz/$SHA" -o "$TMP/p.tgz"
tar -xzf "$TMP/p.tgz" -C "$TMP"
for f in $FILES; do cp "$TMP/$P/$f" "$f"; done
rm -rf "$TMP"

C="docker compose --env-file .env -f docker-compose.production.yml -f docker-compose.proxy.yml -f docker-compose.monitor.yml"
echo "4/4 Construindo e subindo só app, queue e scheduler..."
$C build app
$C up -d app queue scheduler
sleep 15
echo "Nome lido pelo painel: $(docker exec erp-app-1 cat /host/hostname) (esperado $(hostname))"
echo "Health: $(curl -fsS http://127.0.0.1:8080/api/v1/health)"
echo "lojanarua: $(curl -sI https://lojanarua.com.br | head -1)"
echo "lojasdaquebrada: $(curl -sI https://lojasdaquebrada.com.br | head -1)"
echo "Pronto. Backup: $BACKUP"
