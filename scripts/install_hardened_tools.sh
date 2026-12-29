#!/bin/sh
set -eu
umask 077
HARDENED_ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)"
# shellcheck source=scripts/hardened_toolchain_location.sh
. "$HARDENED_ROOT/scripts/hardened_toolchain_location.sh"
hardened_toolchain_location
verify() {
  python3 "$HARDENED_ROOT/scripts/hardened_toolchain_artifact.py" verify "$1" "$HARDENED_MANIFEST" "$HARDENED_ARCH"
}
# External or CI artifact directories may be used, but never overwritten.
if [ -n "${FARTURA_TOOLCHAIN_DIR:-}" ]; then
  verify "$HARDENED_DIRECTORY"
  sh "$HARDENED_ROOT/scripts/verify_hardened_tools_fresh.sh" "$HARDENED_DIRECTORY"
  exit 0
fi
mkdir -p "$HARDENED_HOME"
[ ! -L "$HARDENED_HOME" ] && [ -d "$HARDENED_HOME" ] || exit 1
exec 9>"$HARDENED_HOME/.install.lock"
flock 9
if [ -e "$HARDENED_DIRECTORY" ] || [ -L "$HARDENED_DIRECTORY" ]; then
  verify "$HARDENED_DIRECTORY"
  sh "$HARDENED_ROOT/scripts/verify_hardened_tools_fresh.sh" "$HARDENED_DIRECTORY"
  exit 0
fi
WORK="$(mktemp -d "$HARDENED_HOME/.build.XXXXXX")"
trap 'rm -rf "$WORK"' EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
sh "$HARDENED_ROOT/scripts/build_hardened_tools.sh" "$WORK/built"
verify "$WORK/built"
mkdir "$WORK/ready"
for tool in actionlint gitleaks docker-compose trivy k6; do
  install -m 0700 "$WORK/built/$tool" "$WORK/ready/$tool"
done
verify "$WORK/ready"
sh "$HARDENED_ROOT/scripts/verify_hardened_tools_fresh.sh" "$WORK/ready"
# Atomic publication under a private, locked location; never replace an existing bundle.
mv -T --no-clobber "$WORK/ready" "$HARDENED_DIRECTORY"
verify "$HARDENED_DIRECTORY"
