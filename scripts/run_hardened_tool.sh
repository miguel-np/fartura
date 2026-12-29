#!/bin/sh
set -eu
ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)"
tool="${1:?A verified tool name is required}"
shift
binary="$(sh "$ROOT/scripts/resolve_hardened_tool.sh" "$tool")"
exec "$binary" "$@"
