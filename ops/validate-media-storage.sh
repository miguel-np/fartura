#!/bin/sh
set -eu

ROOT="${FARTURA_ROOT:-/opt/fartura}"
CURRENT="$ROOT/current"

[ -L "$CURRENT" ] || { echo "No current Fartura release is installed." >&2; exit 1; }
[ -f "$CURRENT/compose.prod.yaml" ] || { echo "Production Compose file is missing." >&2; exit 1; }

RUNTIME_ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)"
FARTURA_TOOLCHAIN_HOME="${FARTURA_TOOLCHAIN_HOME:-$ROOT/toolchains}" \
  sh "$RUNTIME_ROOT/scripts/run_hardened_tool.sh" docker-compose --project-name fartura \
  --project-directory "$CURRENT" \
  -f "$CURRENT/compose.prod.yaml" \
  exec -T app php bin/console --env=prod media:storage-check
