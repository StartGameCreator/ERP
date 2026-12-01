#!/bin/sh
# Atualiza /srv/erp (cópia sem Git): a API passa a responder 401 sem login, em vez de 500.
# Não reinicia Caddy, Postgres nem Redis (o Caddy atende também o lojasdaquebrada).
set -eu
DIR=${DIR:-/srv/erp}
SHA=07e9f3121e321b5fb5dedf6997a552aa1e07159c
P="ERP-$SHA"
cd "$DIR"

echo "1/4 Conferindo se os arquivos que serão alterados estão na versão esperada..."
ok=1
while read -r hash file; do
  [ "$(sha256sum "$file" | cut -c1-16)" = "$hash" ] || { echo "  DIFERENTE: $file (foi alterado no servidor)"; ok=0; }
done <<LIST
c2797e3d1bc16c34 bootstrap/app.php
6bd4a6b68c316380 tests/Feature/Foundation/ProtectedRoutesTest.php
LIST
[ "$ok" = 1 ] || { echo "Parei sem mudar nada. Mande esta saída para o Claude."; exit 1; }

BACKUP=/root/erp-antes-401-$(date +%Y%m%d-%H%M%S).tgz
echo "2/4 Backup em $BACKUP"
tar czf "$BACKUP" bootstrap/app.php tests/Feature/Foundation/ProtectedRoutesTest.php

echo "3/4 Baixando os arquivos novos..."
TMP=$(mktemp -d)
curl -fsSL "https://codeload.github.com/StartGameCreator/ERP/tar.gz/$SHA" -o "$TMP/p.tgz"
tar -xzf "$TMP/p.tgz" -C "$TMP"
cp "$TMP/$P/bootstrap/app.php" bootstrap/app.php
cp "$TMP/$P/tests/Feature/Foundation/ProtectedRoutesTest.php" tests/Feature/Foundation/ProtectedRoutesTest.php
rm -rf "$TMP"

C="docker compose --env-file .env -f docker-compose.production.yml -f docker-compose.proxy.yml -f docker-compose.monitor.yml"
echo "4/4 Construindo e subindo só app, queue e scheduler..."
$C build app
$C up -d app queue scheduler
sleep 15
echo "Sem login, sem pedir JSON: $(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8080/api/v1/audit-logs) (esperado 401)"
echo "Health: $(curl -fsS http://127.0.0.1:8080/api/v1/health)"
echo "lojanarua: $(curl -sI https://lojanarua.com.br | head -1)"
echo "lojasdaquebrada: $(curl -sI https://lojasdaquebrada.com.br | head -1)"
echo "Pronto. Backup: $BACKUP"
