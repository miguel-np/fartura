#!/bin/sh
set -eu
umask 077

ROOT="${FARTURA_ROOT:-/opt/fartura}"
CURRENT="$ROOT/current"
PREVIOUS="$ROOT/previous"
PROJECT="fartura"

exec 9>"$ROOT/.release.lock"
flock -n 9 || { echo 'Another release operation is running.' >&2; exit 1; }
[ -L "$PREVIOUS" ] || { echo 'No previous release is available.' >&2; exit 1; }
RELEASE="$(readlink -f "$PREVIOUS")"
case "$RELEASE" in "$ROOT/releases/"*) ;; *) echo 'Invalid previous release path.' >&2; exit 1 ;; esac
sha="$(basename "$RELEASE")"
case "$sha" in *[!0-9a-f]*|'') exit 1 ;; esac
[ "${#sha}" -eq 40 ] || exit 1
[ "$(git -C "$RELEASE" rev-parse HEAD)" = "$sha" ] || exit 1
[ -z "$(git -C "$RELEASE" status --porcelain --untracked-files=all)" ] || exit 1
# Use the policy shipped with this script, not a legacy target's policy.
RUNTIME_ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)"
# A rollback must also keep subsequent scheduled operations on the verified policy.
[ -f "$RELEASE/scripts/resolve_hardened_tool.sh" ] || {
  echo 'Previous release predates the verified toolchain policy.' >&2; exit 1;
}
for arch in amd64 arm64; do
  cmp -s "$RUNTIME_ROOT/tools/hardened/approved/$arch.sha256" "$RELEASE/tools/hardened/approved/$arch.sha256" || {
    echo 'Previous release uses a different toolchain policy; prepare a verified recovery release instead.' >&2; exit 1;
  }
done
# shellcheck source=ops/runtime-images.sh
. "$RUNTIME_ROOT/ops/runtime-images.sh"
FARTURA_IMAGE="fartura:$sha"
export FARTURA_IMAGE
domain="$(sed -n 's/^FARTURA_DOMAIN=//p' "$RELEASE/.env" | tail -n 1)"
[ -n "$domain" ] || exit 1
report_dir="$(mktemp -d "$ROOT/.rollback-scan.XXXXXX")"
HARDENED_REPORT_DIR="$report_dir"
export HARDENED_REPORT_DIR
started=0
cleanup() {
  status=$?
  rm -rf "$report_dir"
  if [ "$status" -ne 0 ] && [ "$started" -eq 1 ]; then
    echo 'Rollback startup did not complete; the current release pointer was not changed. Inspect the services before recovery.' >&2
  fi
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

# Reject old references/missing images. Never rebuild or pull a rollback image.
runtime_verify_compose
runtime_scan app caddy postgres redis aws
runtime_verify_scan_identity app caddy postgres redis aws
started=1
runtime_compose up -d --no-build --pull never --wait --wait-timeout 120
runtime_verify_scan_identity app caddy postgres redis aws
runtime_verify_running database "$RUNTIME_POSTGRES"
runtime_verify_running redis "$RUNTIME_REDIS"
runtime_verify_running app "$FARTURA_IMAGE"
runtime_verify_running worker "$FARTURA_IMAGE"
runtime_verify_running web "$RUNTIME_CADDY"
curl --fail --silent --show-error --retry 20 --retry-delay 2 "https://$domain/health/ready" >/dev/null
ln -sfn "$RELEASE" "$CURRENT"
echo "Rolled back application to $sha. Database schema was not rolled back."
