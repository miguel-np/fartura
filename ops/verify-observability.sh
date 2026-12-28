#!/bin/sh
set -eu

SCRIPT_DIR="$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd)"
BASE_URL="${FARTURA_BASE_URL:-}"
METRICS_TOKEN="${FARTURA_METRICS_TOKEN:-}"

if [ -z "$BASE_URL" ]; then
  DOMAIN="${FARTURA_DOMAIN:-}"
  [ -n "$DOMAIN" ] || { printf '%s\n' 'Set FARTURA_BASE_URL or FARTURA_DOMAIN.' >&2; exit 2; }
  BASE_URL="https://$DOMAIN"
fi

case "$BASE_URL" in
  https://*) ;;
  *) printf '%s\n' 'FARTURA_BASE_URL must use HTTPS.' >&2; exit 2 ;;
esac

[ "$BASE_URL" != "https://" ] || { printf '%s\n' 'A hostname is required.' >&2; exit 2; }
[ -n "$METRICS_TOKEN" ] || { printf '%s\n' 'FARTURA_METRICS_TOKEN is required.' >&2; exit 2; }
BASE_URL="${BASE_URL%/}"

check_health() {
  path="$1"
  status="$(curl --silent --output /dev/null --write-out '%{http_code}' --max-time 10 "$BASE_URL$path" || true)"
  if [ "$status" != "200" ]; then
    printf 'ERROR: %s returned HTTP %s.\n' "$path" "${status:-unknown}" >&2
    return 1
  fi
  printf 'OK: %s returned HTTP 200.\n' "$path"
}

check_health '/health/live'
check_health '/health/ready'

metrics_file="$(mktemp)"
trap 'rm -f "$metrics_file"' EXIT HUP INT TERM
curl --fail --silent --show-error --max-time 10 \
  -H "Authorization: Bearer $METRICS_TOKEN" \
  "$BASE_URL/metrics" > "$metrics_file"

printf '%s\n' 'OK: authenticated /metrics endpoint responded.'
sh "$SCRIPT_DIR/check-observability-metrics.sh" "$metrics_file"
printf '%s\n' 'Observability smoke check passed.'
