#!/usr/bin/env bash
# Backup do ambiente Docker (desenvolvimento): banco via contêiner erp_postgres + arquivos enviados (storage/app),
# criptografado com BACKUP_PASSPHRASE (AES-256). Em produção use o comando agendado `php artisan erp:backup`.
#
# Uso: BACKUP_PASSPHRASE='…' bash scripts/backup-docker.sh [pasta-de-destino]   (padrão: ./backups)
set -euo pipefail
cd "$(dirname "$0")/.."

: "${BACKUP_PASSPHRASE:?Defina BACKUP_PASSPHRASE (16+ caracteres) — guarde-a fora do servidor.}"
[ "${#BACKUP_PASSPHRASE}" -ge 16 ] || { echo "BACKUP_PASSPHRASE precisa ter 16+ caracteres." >&2; exit 1; }
dest="${1:-backups}"
mkdir -p "$dest"
chmod 700 "$dest"

env_val() { grep -E "^$1=" .env | head -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//'; }
db="$(env_val DB_DATABASE)"
user="$(env_val DB_USERNAME)"
stamp="$(date -u +%Y%m%d-%H%M%S)"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

echo "→ Banco ${db} (pg_dump no contêiner erp_postgres)…"
docker exec -e PGPASSWORD="$(env_val DB_PASSWORD)" erp_postgres pg_dump --format=custom --no-owner --no-privileges -U "$user" -d "$db" > "$work/database.dump"
echo "→ Arquivos enviados (storage/app)…"
tar -czf "$work/files.tar.gz" -C storage/app .
printf '{"created_at":"%s","database":"%s","source":"docker"}\n' "$(date -u +%FT%TZ)" "$db" > "$work/manifest.json"
tar -cf "$work/bundle.tar" -C "$work" database.dump files.tar.gz manifest.json
out="$dest/erp-backup-${stamp}.tar.enc"
openssl enc -aes-256-cbc -pbkdf2 -iter 200000 -salt -in "$work/bundle.tar" -out "$out" -pass env:BACKUP_PASSPHRASE
(cd "$dest" && sha256sum "$(basename "$out")" > "$(basename "$out").sha256")
echo "✔ Backup: $out ($(du -h "$out" | cut -f1))"
