#!/usr/bin/env bash
# Atalho: o script oficial fica em scripts/parar.sh (este arquivo da raiz era uma copia antiga).
exec bash "$(cd "$(dirname "$0")" && pwd)/scripts/parar.sh" "$@"
