#!/usr/bin/env bash
# FASE 1 - ETAPA 2: instala SOMENTE o que faltar (apt oficial do Debian 13).
# Pede confirmacao antes de instalar. Nao adiciona repositorios de terceiros.
set -u

PKGS=(php8.4-cli php8.4-fpm php8.4-pgsql php8.4-curl php8.4-xml php8.4-mbstring
      php8.4-zip php8.4-gd php8.4-intl php8.4-bcmath php8.4-redis php8.4-sqlite3
      composer git nginx unzip curl ca-certificates rsync openssl)

missing=()
for p in "${PKGS[@]}"; do
  dpkg -s "$p" >/dev/null 2>&1 || missing+=("$p")
done

echo "== Pacotes APT faltando =="
if [ ${#missing[@]} -eq 0 ]; then
  echo "Nenhum."
else
  printf ' - %s\n' "${missing[@]}"
  echo
  echo "AVISO: nginx e php8.4-fpm iniciam como servicos ao serem instalados (nginx usa a porta 80)."
  read -r -p "Instalar agora com sudo apt? [s/N] " ans
  if [[ "$ans" =~ ^[sS]$ ]]; then
    sudo apt-get update && sudo apt-get install -y "${missing[@]}" || { echo "Falha no apt."; exit 1; }
  else
    echo "Instalacao ignorada."
  fi
fi

echo; echo "== Node.js =="
if command -v node >/dev/null 2>&1; then
  ver="$(node -v | sed 's/^v//')"; major="${ver%%.*}"; minor="$(echo "$ver" | cut -d. -f2)"
  echo "node v$ver | npm $(npm -v 2>/dev/null)"
  if [ "$major" -lt 20 ] || { [ "$major" -eq 20 ] && [ "$minor" -lt 19 ]; }; then
    echo "ATENCAO: Vite atual exige Node >= 20.19 (ou >= 22.12). Versao insuficiente."
    NODE_BAD=1
  fi
else
  echo "Node ausente."; NODE_BAD=1
fi
if [ "${NODE_BAD:-0}" = 1 ]; then
  cat <<'TXT'
Opcoes (NADA sera instalado automaticamente; escolha e me avise):
  A) nvm (por usuario, sem tocar no sistema):  https://github.com/nvm-sh/nvm  ->  nvm install --lts
  B) Repositorio NodeSource (terceiros, global):  https://github.com/nodesource/distributions
Justificativa: o Node do repositorio Debian pode ser anterior a exigencia do Vite.
TXT
fi

echo; echo "== Docker =="
if command -v docker >/dev/null 2>&1; then
  docker --version; docker compose version 2>&1 | head -n1
  id -nG | tr ' ' '\n' | grep -qx docker || echo "ATENCAO: usuario fora do grupo 'docker' (use sudo ou: sudo usermod -aG docker \$USER e relogue)."
else
  cat <<'TXT'
Docker ausente. Opcoes (NADA sera instalado automaticamente):
  A) Repositorio oficial Docker para Debian: https://docs.docker.com/engine/install/debian/  (docker-ce + plugin compose)
  B) Pacotes do Debian: sudo apt install docker.io docker-compose  (verifique que 'docker compose version' funciona)
TXT
fi

echo; echo "== Resumo de versoes =="
for c in "php -v" "composer --version" "git --version" "nginx -v"; do ${c} 2>&1 | head -n1; done
echo "Proximo passo: bash scripts/02-criar-projeto.sh"
