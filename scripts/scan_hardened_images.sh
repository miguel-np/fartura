#!/bin/sh
set -eu
umask 077
ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)"

# shellcheck source=ops/runtime-images.sh
. "$ROOT/ops/runtime-images.sh"
CADDY_IMAGE="$RUNTIME_CADDY"
POSTGRES_IMAGE="$RUNTIME_POSTGRES"
REDIS_IMAGE="$RUNTIME_REDIS"
AWS_IMAGE="$RUNTIME_AWS"
case "$(uname -m)" in
  x86_64) arch=amd64 ;;
  aarch64) arch=arm64 ;;
  *) echo 'Unsupported scanner architecture.' >&2; exit 2 ;;
esac
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
reports="${HARDENED_REPORT_DIR:-var/ci/hardened-images/$arch}"
mkdir -p "$reports"
TRIVY="$(sh "$ROOT/scripts/resolve_hardened_tool.sh" trivy)"
"$TRIVY" --version
"$TRIVY" image --skip-version-check --disable-telemetry --cache-dir "$TMP/cache" --download-db-only --no-progress
cp "$TMP/cache/db/metadata.json" "$reports/db-metadata.json"
python3 - "$reports/db-metadata.json" <<'PY'
import datetime
import json
import sys
with open(sys.argv[1], encoding='utf-8') as file:
    data = json.load(file)
now = datetime.datetime.now(datetime.timezone.utc)
updated = datetime.datetime.fromisoformat(data['UpdatedAt'].replace('Z', '+00:00'))
downloaded = datetime.datetime.fromisoformat(data['DownloadedAt'].replace('Z', '+00:00'))
if not (datetime.timedelta(0) <= now - updated <= datetime.timedelta(hours=48)):
    raise SystemExit('Vulnerability database is stale or has an invalid timestamp.')
if not (datetime.timedelta(0) <= now - downloaded <= datetime.timedelta(minutes=15)):
    raise SystemExit('Vulnerability database was not freshly downloaded.')
print('Fresh vulnerability database:', updated.isoformat())
PY

failed=0
scan() {
  service="$1"
  image="$2"
  image_id="$(docker image inspect --format '{{.Id}}' "$image")"
  printf '%s\n' "$image_id" > "$reports/$service.image-id"
  if ! "$TRIVY" image --skip-version-check --disable-telemetry --cache-dir "$TMP/cache" \
    --skip-db-update --image-src docker --scanners vuln --ignore-unfixed=false \
    --severity UNKNOWN,LOW,MEDIUM,HIGH,CRITICAL --no-progress --timeout 5m \
    --list-all-pkgs --format json --output "$reports/$service.json" --exit-code 1 "$image"; then
    failed=1
  fi
  if ! python3 "$ROOT/scripts/check_hardened_image_scan.py" "$reports/$service.json" "$service" "$image_id" "$arch"; then
    failed=1
  fi
  case "$service" in caddy|postgres) set -- --required ;; *) set -- ;; esac
  if ! python3 "$ROOT/scripts/check_go_osv.py" "$reports/$service.json" "$reports/$service-osv.json" "$@"; then
    failed=1
  fi
  if [ "$service" = load-storage ] && ! python3 "$ROOT/scripts/check_python_osv.py" \
    "$reports/$service.json" "$ROOT/docker/hardened/load-storage/requirements.lock" "$reports/$service-python-osv.json"; then
    failed=1
  fi
  test "$(docker image inspect --format '{{.Id}}' "$image")" = "$image_id" || failed=1
}
if [ "$#" -eq 0 ]; then
  set -- caddy postgres redis aws
fi
for service in "$@"; do
  case "$service" in
    app) scan app "${APP_IMAGE:?APP_IMAGE required for application scan}" ;;
    caddy) scan caddy "$CADDY_IMAGE" ;;
    postgres) scan postgres "$POSTGRES_IMAGE" ;;
    redis) scan redis "$REDIS_IMAGE" ;;
    aws) scan aws "$AWS_IMAGE" ;;
    load-storage) scan load-storage "${LOAD_STORAGE_IMAGE:?LOAD_STORAGE_IMAGE required for CI emulator scan}" ;;
    *) echo "Unsupported image service: $service" >&2; exit 2 ;;
  esac
done
test "$failed" = 0
