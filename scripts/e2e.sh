#!/usr/bin/env bash
# Testes de ponta a ponta (navegador real) para layout responsivo.
# Uso:  E2E_EMAIL=seu@email E2E_PASSWORD='sua-senha' bash scripts/e2e.sh
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"; cd "$ROOT/frontend"
: "${E2E_EMAIL:?Defina E2E_EMAIL}"; : "${E2E_PASSWORD:?Defina E2E_PASSWORD}"
# Usa E2E_BASE_URL se definido; senao o modo host (5173) ou, se ele estiver parado, o modo Docker (5174).
if [ -z "${E2E_BASE_URL:-}" ]; then
  for u in http://localhost:5173 http://localhost:5174; do
    curl -fsS -o /dev/null "$u" && { E2E_BASE_URL="$u"; break; }
  done
fi
[ -n "${E2E_BASE_URL:-}" ] || { echo "Front-end fora do ar. Rode antes: bash scripts/iniciar.sh ou bash scripts/docker-subir.sh"; exit 1; }
export E2E_BASE_URL; echo "Testando $E2E_BASE_URL"
echo "== Instalando o Chromium do Playwright (necessário só na primeira vez; pode pedir sudo) =="
npx playwright install --with-deps chromium
npx playwright test
