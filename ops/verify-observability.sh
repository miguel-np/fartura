#!/bin/sh
set +x
set -eu
umask 077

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
if [ "$METRICS_TOKEN" != "$(printf '%s' "$METRICS_TOKEN" | LC_ALL=C tr -d '[:cntrl:]')" ]; then
  printf '%s\n' 'FARTURA_METRICS_TOKEN contains control characters.' >&2
  exit 2
fi
BASE_URL="${BASE_URL%/}"

check_health() {
  path="$1"
  status="$(curl --disable --proto '=https' --silent --output /dev/null \
    --write-out '%{http_code}' --max-time 10 "$BASE_URL$path")" || status=000
  if [ "$status" != "200" ]; then
    printf 'ERROR: %s returned HTTP %s.\n' "$path" "$status" >&2
    return 1
  fi
  printf 'OK: %s returned HTTP 200.\n' "$path"
}

check_health '/health/live'
check_health '/health/ready'

metrics_file="$(mktemp)"
trap 'rm -f "$metrics_file"' EXIT
trap 'exit 1' HUP INT TERM
status="$(printf 'Authorization: Bearer %s\n' "$METRICS_TOKEN" |
  curl --disable --proto '=https' --silent --max-time 10 --header @- \
    --output "$metrics_file" --write-out '%{http_code}' "$BASE_URL/metrics")" || status=000
if [ "$status" != "200" ]; then
  printf 'ERROR: authenticated /metrics returned HTTP %s.\n' "$status" >&2
  exit 1
fi

printf '%s\n' 'OK: authenticated /metrics returned HTTP 200.'
sh "$SCRIPT_DIR/check-observability-metrics.sh" "$metrics_file"
printf '%s\n' 'Observability smoke check passed.'
