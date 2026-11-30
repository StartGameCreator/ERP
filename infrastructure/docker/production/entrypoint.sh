#!/bin/sh
# Entrada da imagem de produção: prepara os caches com as variáveis do ambiente e sobe o papel pedido.
#   web       nginx + php-fpm (padrão)
#   queue     worker da fila (fiscal primeiro)
#   scheduler agendador
#   migrate   migrations + permissões + papel restrito do banco (rodar uma vez a cada versão)
set -e
cd /srv/erp
role="${1:-web}"

su_www() { su -s /bin/sh www-data -c "$*"; }
su_www "php artisan config:cache && php artisan route:cache && php artisan event:cache" >/dev/null

case "$role" in
  web)       exec /usr/bin/supervisord -c /etc/supervisor/supervisord.conf ;;
  queue)     exec su -s /bin/sh www-data -c "php artisan queue:work --queue=fiscal,default --sleep=1 --tries=3 --max-time=3600" ;;
  scheduler) exec su -s /bin/sh www-data -c "php artisan schedule:work" ;;
  migrate)
    su_www "php artisan migrate --database=pgsql_owner --force"
    su_www "php artisan db:seed --database=pgsql_owner --class=RolesAndPermissionsSeeder --force"
    exec su -s /bin/sh www-data -c "php artisan erp:db:app-role --no-interaction" ;;
  *) exec "$@" ;;
esac
