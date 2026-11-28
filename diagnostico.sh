#!/usr/bin/env bash
# DIAGNOSTICO - descobre por que o servidor nao sobe na pasta nova.
# Nao altera nada. Rode na RAIZ do projeto novo (onde esta o artisan), dentro do WSL:
#   cd ~/ERP && bash diagnostico.sh
# Gera tambem o arquivo diagnostico.txt (sem senhas) para voce colar na conversa.
set +e
[ -f artisan ] || { echo "ERRO: rode na raiz do projeto (onde esta o artisan)."; exit 1; }
OUT="diagnostico.txt"
exec > >(tee "$OUT") 2>&1

sec() { echo; echo "=================== $* ==================="; }

sec "1. ONDE ESTA O PROJETO"
echo "pasta: $PWD"
case "$PWD" in
  /mnt/*) echo "AVISO: pasta dentro de /mnt/ (disco do Windows) = LENTO no WSL. O ideal e ~/ERP." ;;
  *) echo "OK: pasta no sistema de arquivos do Linux." ;;
esac
echo "usuario: $(whoami)"
echo "WSL: $(grep -qi microsoft /proc/version && echo sim || echo nao)"

sec "2. ARQUIVOS ESSENCIAIS"
for f in artisan .env composer.json docker-compose.yml compose.yaml vendor/autoload.php \
         frontend/package.json frontend/vite.config.ts frontend/node_modules scripts/iniciar.sh scripts/parar.sh; do
  [ -e "$f" ] && echo "OK       $f" || echo "FALTANDO $f"
done
echo; echo "Arquivos .bat / .sh na raiz e em scripts/:"
ls -la *.bat *.sh scripts/ 2>/dev/null

sec "3. FIM DE LINHA WINDOWS (CRLF) - causa classica de 'command not found \\r'"
for f in .env scripts/*.sh *.sh artisan; do
  [ -f "$f" ] && grep -q $'\r' "$f" && echo "CRLF em: $f   (corrigir: sed -i 's/\\r$//' $f)"
done
echo "(se nada apareceu acima, esta tudo certo)"

sec "4. CAMINHOS ANTIGOS FIXOS NOS SCRIPTS"
grep -nE '/mnt/c/ERP|C:\\\\ERP|C:/ERP|\\\\wsl' scripts/* *.bat *.sh 2>/dev/null || echo "nenhum caminho antigo encontrado"

sec "5. .env (somente chaves relevantes, sem senhas)"
grep -E '^(APP_URL|APP_KEY|DB_CONNECTION|DB_HOST|DB_PORT|DB_DATABASE|DB_USERNAME|REDIS_HOST|REDIS_PORT|CACHE_STORE|SESSION_DRIVER|QUEUE_CONNECTION|SESSION_DOMAIN|SANCTUM_STATEFUL_DOMAINS|FRONTEND_URL|LOG_STACK|MFA_ISSUER)=' .env 2>/dev/null \
  | sed -E 's/^(APP_KEY=).+/\1(definida)/'
grep -q '^APP_KEY=.\+' .env 2>/dev/null || echo "AVISO: APP_KEY vazia (rode: php artisan key:generate)"

sec "6. PORTAS EM USO (5173 vite, 8001 laravel, 5432 postgres, 6379 redis)"
ss -ltnp 2>/dev/null | grep -E ':(5173|8001|5432|6379|5672|15672)\b' || echo "nenhuma dessas portas esta ouvindo"

sec "7. DOCKER"
if command -v docker >/dev/null 2>&1; then
  docker info >/dev/null 2>&1 && echo "docker: OK (daemon respondendo)" || echo "ERRO: docker instalado mas o daemon NAO responde (abra o Docker Desktop / habilite integracao WSL)"
  echo; echo "-- containers (todos, inclusive parados) --"
  docker ps -a --format 'table {{.Names}}\t{{.Status}}\t{{.Ports}}' 2>&1
  echo; echo "-- volumes --"
  docker volume ls 2>&1 | grep -iE 'erp|postgres|redis|DRIVER' 
  echo; echo "-- compose deste projeto --"
  docker compose ps -a 2>&1 | head -20
  echo "nome do projeto compose: $(docker compose config 2>/dev/null | sed -n 's/^name: //p')"
  grep -nE 'container_name|^\s+- .*:/var/lib|volumes:|name:' docker-compose.yml compose.yaml 2>/dev/null | head -20
else
  echo "ERRO: docker nao encontrado no WSL"
fi

sec "8. PHP / COMPOSER / BANCO"
php -v 2>&1 | head -1
php artisan --version 2>&1 | head -3
echo; echo "-- migrations --"
php artisan migrate:status 2>&1 | tail -20
echo; echo "-- usuarios no banco --"
php artisan tinker --execute='echo \App\Models\User::count()." usuario(s)";' 2>&1 | tail -3

sec "9. PERMISSOES"
ls -ld storage bootstrap/cache 2>&1
touch storage/logs/.teste 2>/dev/null && { echo "storage/logs gravavel: OK"; rm -f storage/logs/.teste; } || echo "ERRO: storage/logs NAO e gravavel (rode: sudo chown -R \$USER storage bootstrap/cache && chmod -R u+rwX storage bootstrap/cache)"

sec "10. FRONT-END (Node / Vite / binarios nativos)"
echo "node: $(node -v 2>&1)   npm: $(npm -v 2>&1)"
if [ -d frontend/node_modules ]; then
  echo "pacotes nativos instalados (precisam ser 'linux', nao 'win32'):"
  ls frontend/node_modules/@rollup 2>/dev/null | grep -E 'rollup-' 
  ls frontend/node_modules/@esbuild 2>/dev/null
  ls frontend/node_modules/@tailwindcss 2>/dev/null | grep -E 'oxide'
  ( cd frontend && node -e "import('vite').then(()=>console.log('vite: carrega OK')).catch(e=>console.log('vite: ERRO ->',e.message.split('\n')[0]))" )
  ( cd frontend && node -e "import('@tailwindcss/vite').then(()=>console.log('tailwind plugin: OK')).catch(e=>console.log('tailwind plugin: ERRO ->',e.message.split('\n')[0]))" )
else
  echo "frontend/node_modules NAO existe (rode: cd frontend && npm install)"
fi

sec "11. CONTEUDO DOS SCRIPTS DE INICIO"
for f in scripts/iniciar.sh scripts/parar.sh *.bat; do
  [ -f "$f" ] && { echo; echo "----- $f -----"; cat "$f"; }
done

sec "12. ULTIMOS LOGS"
for f in scripts/logs/* .logs/* storage/logs/laravel*.log; do
  [ -f "$f" ] && { echo; echo "----- $f (ultimas 15 linhas) -----"; tail -15 "$f"; }
done 2>/dev/null

echo; echo "Pronto. Cole aqui o conteudo de $PWD/$OUT"
