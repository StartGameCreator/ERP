#!/usr/bin/env bash
# Restaura um backup (erp:backup ou backup-docker.sh) NUM BANCO NOVO, sem tocar no banco em uso.
# Os arquivos enviados vão para uma pasta separada; copie-os para storage/app só depois de conferir.
#
# Uso: BACKUP_PASSPHRASE='…' bash scripts/backup-restaurar.sh ARQUIVO.tar.enc BANCO_DESTINO [--docker] [--sobrescrever]
#   --docker        usa pg_restore/psql do contêiner erp_postgres (ambiente de desenvolvimento)
#   --sobrescrever  permite restaurar num banco que já tem tabelas (APAGA o conteúdo dele: use com certeza absoluta)
set -euo pipefail
cd "$(dirname "$0")/.."

file="${1:?Informe o arquivo do backup (.tar.enc)}"
target="${2:?Informe o nome do banco de destino (ex.: erp_restaurado)}"
shift 2
docker_mode=0; overwrite=0
for arg in "$@"; do case "$arg" in --docker) docker_mode=1 ;; --sobrescrever) overwrite=1 ;; *) echo "Opção desconhecida: $arg" >&2; exit 1 ;; esac; done
: "${BACKUP_PASSPHRASE:?Defina BACKUP_PASSPHRASE (a mesma usada no backup).}"

if [ -f "$file.sha256" ]; then (cd "$(dirname "$file")" && sha256sum -c "$(basename "$file").sha256") || { echo "Checksum não confere: arquivo corrompido?" >&2; exit 1; }; fi

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -in "$file" -out "$work/bundle.tar" -pass env:BACKUP_PASSPHRASE
tar -xf "$work/bundle.tar" -C "$work"
echo "Backup de: $(cat "$work/manifest.json")"

env_val() { grep -E "^$1=" .env | head -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//'; }
user="$(env_val DB_USERNAME)"
export PGPASSWORD="$(env_val DB_PASSWORD)"
if [ "$docker_mode" = 1 ]; then
  psql_() { docker exec -i -e PGPASSWORD erp_postgres psql -U "$user" "$@"; }
  restore_() { docker exec -i -e PGPASSWORD erp_postgres pg_restore -U "$user" "$@"; }
else
  psql_() { psql -h "$(env_val DB_HOST)" -p "$(env_val DB_PORT)" -U "$user" "$@"; }
  restore_() { pg_restore -h "$(env_val DB_HOST)" -p "$(env_val DB_PORT)" -U "$user" "$@"; }
fi

exists="$(psql_ -d postgres -tAc "SELECT 1 FROM pg_database WHERE datname = '$target'")"
if [ "$exists" != "1" ]; then
  psql_ -d postgres -c "CREATE DATABASE \"$target\""
else
  tables="$(psql_ -d "$target" -tAc "SELECT count(*) FROM information_schema.tables WHERE table_schema = 'public'")"
  if [ "$tables" != "0" ] && [ "$overwrite" != 1 ]; then
    echo "O banco '$target' já tem $tables tabela(s). Escolha outro nome ou use --sobrescrever (apaga o conteúdo)." >&2; exit 1
  fi
fi
extra=(); [ "$overwrite" = 1 ] && extra=(--clean --if-exists)
restore_ --no-owner --no-privileges "${extra[@]}" -d "$target" < "$work/database.dump"

out="restaurado/${target}-arquivos"
mkdir -p "$out"
tar -xzf "$work/files.tar.gz" -C "$out"
echo "✔ Banco restaurado em '$target'. Arquivos em $out (copie para storage/app depois de conferir)."
echo "  Lembrete: o banco restaurado precisa da mesma APP_KEY para ler os campos criptografados."
