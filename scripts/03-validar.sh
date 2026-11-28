#!/usr/bin/env bash
# FASE 1 - ETAPAS 6 e 7: validacao e relatorio. Somente leitura (exceto build do frontend).
# Uso: cd /opt/projetos/erp-white-label && bash scripts/03-validar.sh | tee relatorio-fase1.txt
ROOT="$(cd "$(dirname "$0")/.." && pwd)"; cd "$ROOT"
ok=0; fail=0
t() { # descricao, comando...
  d="$1"; shift
  out="$("$@" 2>&1)"; rc=$?
  if [ $rc -eq 0 ]; then echo "[OK]   $d"; ok=$((ok+1)); else echo "[FALHA] $d"; echo "$out" | head -5 | sed 's/^/        /'; fail=$((fail+1)); fi
  return 0
}
if [ -f artisan ]; then BACKEND="."; else BACKEND="backend"; fi
[ -f .env ] && { set -a; . ./.env; set +a; }

echo "===== VERSOES ====="
for c in "php -v" "composer --version" "node --version" "npm --version" "git --version" "docker --version" "docker compose version"; do
  echo "$ $c"; $c 2>&1 | head -n1
done

echo; echo "===== LARAVEL ====="
cd $BACKEND
php artisan --version
php artisan about --only=environment,drivers 2>&1 | head -30
echo "--- route:list ---"; php artisan route:list 2>&1 | head -20
cd "$ROOT"

echo; echo "===== TESTES ====="
t "PHP >= 8.4"                      php -r 'exit(version_compare(PHP_VERSION,"8.4.0",">=")?0:1);'
for e in pdo_pgsql redis mbstring intl bcmath gd zip curl xml; do t "Extensao PHP $e" php -r "exit(extension_loaded('$e')?0:1);"; done
t "Containers saudaveis"            bash -c "docker compose ps --format '{{.Health}}' | grep -qv unhealthy && [ \$(docker compose ps --format '{{.Health}}' | grep -c healthy) -ge 3 ]"
t "PostgreSQL 17 (pg_isready)"      docker exec erp_postgres pg_isready -U "$DB_USERNAME" -d "$DB_DATABASE"
t "PostgreSQL versao 17"            bash -c "docker exec erp_postgres psql -U $DB_USERNAME -d $DB_DATABASE -tAc 'show server_version' | grep -q '^17'"
t "Laravel -> PostgreSQL (db:show)" bash -c "cd $BACKEND && php artisan db:show --counts >/dev/null"
t "Migrations aplicadas"            bash -c "cd $BACKEND && php artisan migrate:status | grep -q Ran"
t "Redis PING"                      bash -c "docker exec erp_redis redis-cli -a '$REDIS_PASSWORD' ping 2>/dev/null | grep -q PONG"
t "Laravel -> Redis" bash -c "cd $BACKEND && php artisan tinker --execute=\"Cache::store('redis')->put('ping','pong',10); echo Cache::store('redis')->get('ping');\" | grep -q pong"
t "RabbitMQ ping"                   docker exec erp_rabbitmq rabbitmq-diagnostics -q ping
t "RabbitMQ painel (127.0.0.1:${RABBITMQ_MANAGEMENT_PORT:-15672})" bash -c "curl -fsS -o /dev/null -u '$RABBITMQ_USER:$RABBITMQ_PASSWORD' http://127.0.0.1:${RABBITMQ_MANAGEMENT_PORT:-15672}/api/overview"
t "Portas somente em loopback"      bash -c "! ss -tln | grep -E ':(5432|6379|5672|15672) ' | grep -vE '127\.0\.0\.1|\[::1\]'"
t "Rota sanctum/csrf-cookie"        bash -c "cd $BACKEND && php artisan route:list | grep -q csrf-cookie"
t "Frontend: npm run build"         bash -c "cd frontend && npm run build"
t ".env fora do Git"                bash -c "! git ls-files | grep -qE '(^|/)\.env$'"

echo; echo "===== PORTAS ====="
ss -tlnp 2>/dev/null | grep -E ':(80|5432|6379|5672|15672|5173|8001) ' || echo "(nenhuma)"
echo; echo "===== RESULTADO: $ok OK / $fail FALHAS ====="
[ $fail -eq 0 ] && echo "Ambiente validado." || echo "Ha falhas: envie esta saida completa para correcao."
