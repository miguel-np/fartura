#!/bin/sh
set -eu
umask 077
HARDENED_ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)"
# shellcheck source=scripts/hardened_toolchain_location.sh
. "$HARDENED_ROOT/scripts/hardened_toolchain_location.sh"
TOOLS="${1:?Absolute native toolchain directory required}"
case "$TOOLS" in /*) ;; *) exit 2 ;; esac
hardened_toolchain_location
verify() {
  python3 "$HARDENED_ROOT/scripts/hardened_toolchain_artifact.py" verify "$1" "$HARDENED_MANIFEST" "$HARDENED_ARCH"
}
verify "$TOOLS"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
mkdir -p "$WORK/rootfs/usr/local/bin"
for tool in actionlint gitleaks docker-compose trivy k6; do
  cp "$TOOLS/$tool" "$WORK/rootfs/usr/local/bin/$tool"
done
verify "$WORK/rootfs/usr/local/bin"
TRIVY="$TOOLS/trivy"
"$TRIVY" image --skip-version-check --disable-telemetry --cache-dir "$WORK/cache" --download-db-only --no-progress
python3 - "$WORK/cache/db/metadata.json" <<'PY'
import datetime
import json
import sys
with open(sys.argv[1], encoding="utf-8") as file:
    data = json.load(file)
now = datetime.datetime.now(datetime.timezone.utc)
for key, age in (("UpdatedAt", datetime.timedelta(hours=48)), ("DownloadedAt", datetime.timedelta(minutes=15))):
    stamp = datetime.datetime.fromisoformat(data[key].replace("Z", "+00:00"))
    if not datetime.timedelta(0) <= now - stamp <= age:
        raise SystemExit("Vulnerability database is not fresh.")
PY
"$TRIVY" rootfs --skip-version-check --disable-telemetry --cache-dir "$WORK/cache" \
  --skip-db-update --scanners vuln --ignore-unfixed=false \
  --severity UNKNOWN,LOW,MEDIUM,HIGH,CRITICAL --no-progress --timeout 5m \
  --list-all-pkgs --format json --output "$WORK/scan.json" --exit-code 1 "$WORK/rootfs"
python3 "$HARDENED_ROOT/scripts/check_hardened_tools_scan.py" verify "$WORK/scan.json" "$TOOLS" "$HARDENED_ARCH"
python3 "$HARDENED_ROOT/scripts/check_go_osv.py" "$WORK/scan.json" "$WORK/osv.json" --required
verify "$TOOLS"
echo 'Fresh toolchain vulnerability checks passed.'
