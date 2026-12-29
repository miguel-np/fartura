#!/bin/sh
set -eu
HARDENED_ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)"
# shellcheck source=scripts/hardened_toolchain_location.sh
. "$HARDENED_ROOT/scripts/hardened_toolchain_location.sh"
tool="${1:?A verified tool name is required}"
case "$tool" in actionlint|gitleaks|docker-compose|trivy|k6) ;; *) exit 2 ;; esac
hardened_toolchain_location
if ! python3 "$HARDENED_ROOT/scripts/hardened_toolchain_artifact.py" verify-tool \
  "$HARDENED_DIRECTORY" "$HARDENED_MANIFEST" "$HARDENED_ARCH" --tool "$tool" >/dev/null; then
  echo 'Verified toolchain unavailable. Prepare it with scripts/install_hardened_tools.sh.' >&2
  exit 1
fi
printf '%s\n' "$HARDENED_DIRECTORY/$tool"
