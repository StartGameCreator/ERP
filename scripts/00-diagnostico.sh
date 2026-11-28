#!/usr/bin/env bash
# FASE 1 - ETAPA 1: DIAGNOSTICO (SOMENTE LEITURA)
# Nao instala, nao altera e nao remove nada.
# Uso: bash diagnostico.sh | tee diagnostico.txt

sec() { printf '\n===== %s =====\n' "$1"; }
chk() { # nome, comando de versao
  if command -v "$1" >/dev/null 2>&1; then
    printf '%-12s OK  -> %s\n' "$1" "$(eval "$2" 2>&1 | head -n1)"
  else
    printf '%-12s NAO INSTALADO\n' "$1"
  fi
}

sec "1. SISTEMA OPERACIONAL"
grep -E '^(PRETTY_NAME|VERSION_ID|VERSION_CODENAME)=' /etc/os-release
cat /etc/debian_version 2>/dev/null
uname -r

sec "2. ARQUITETURA"
uname -m
dpkg --print-architecture 2>/dev/null
lscpu 2>/dev/null | grep -E 'Model name|^CPU\(s\)'

sec "3. PHP"
chk php "php -v"
chk php-fpm8.4 "php-fpm8.4 -v"
dpkg -l 2>/dev/null | awk '/^ii +php/{print $2, $3}'

sec "4. EXTENSOES PHP (exigidas)"
if command -v php >/dev/null 2>&1; then
  mods="$(php -m 2>/dev/null | tr 'A-Z' 'a-z')"
  for e in pdo_pgsql pgsql curl xml dom mbstring zip gd intl bcmath redis openssl tokenizer fileinfo ctype json pcntl sockets; do
    if echo "$mods" | grep -qx "$e"; then echo "$e: OK"; else echo "$e: FALTA"; fi
  done
else
  echo "PHP ausente: todas as extensoes faltam."
fi

sec "5. COMPOSER / NODE / NPM / GIT"
chk composer "composer --version --no-interaction"
chk node "node --version"
chk npm "npm --version"
chk git "git --version"

sec "6. NGINX"
chk nginx "nginx -v"

sec "7. DOCKER"
chk docker "docker --version"
docker compose version 2>&1 | head -n1
systemctl is-active docker 2>&1
id -nG | tr ' ' '\n' | grep -qx docker && echo "usuario no grupo docker: SIM" || echo "usuario no grupo docker: NAO"

sec "8. POSTGRESQL / REDIS / RABBITMQ (locais)"
chk psql "psql --version"
chk redis-server "redis-server --version"
chk rabbitmqctl "rabbitmqctl version"
systemctl list-units --type=service --no-pager 2>/dev/null | grep -Ei 'postgres|redis|rabbit' || echo "nenhum servico local ativo"

sec "9. DISCO"
df -h / /opt /home 2>/dev/null

sec "10. MEMORIA / SWAP"
free -h

sec "11. PORTAS EM USO (alvos: 80 443 5432 6379 5672 15672 5173 8000)"
ss -tulnp 2>/dev/null | grep -E ':(80|443|5432|6379|5672|15672|5173|8000)\b' || echo "nenhuma das portas-alvo esta ocupada"

sec "12. DIRETORIO DO PROJETO"
ls -ld /opt /opt/projetos /opt/projetos/erp-white-label 2>&1
echo "usuario atual: $(whoami)  | sudo: $(sudo -n true 2>/dev/null && echo sim || echo requer senha/nao)"

echo
echo "Fim do diagnostico. Nada foi alterado."
