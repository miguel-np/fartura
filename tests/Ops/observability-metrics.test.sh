#!/bin/sh
set -eu

ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/../.." && pwd)"
CHECKER="$ROOT/ops/check-observability-metrics.sh"
TMP_DIR="$(mktemp -d)"
trap 'rm -rf "$TMP_DIR"' EXIT HUP INT TERM

cat > "$TMP_DIR/healthy.prom" <<'METRICS'
fartura_messenger_queue_metrics_available 1
fartura_http_metrics_available 1
fartura_postgres_up 1
fartura_redis_up 1
fartura_messenger_async_messages 0
fartura_messenger_failed_messages 0
fartura_http_responses_total{status_class="5xx"} 2
METRICS

sh "$CHECKER" "$TMP_DIR/healthy.prom" > "$TMP_DIR/healthy.out"
grep -q 'fartura_messenger_queue_metrics_available=1' "$TMP_DIR/healthy.out"
grep -q 'fartura_http_responses_total{status_class="5xx"}=2' "$TMP_DIR/healthy.out"

cat > "$TMP_DIR/unavailable.prom" <<'METRICS'
fartura_messenger_queue_metrics_available 0
fartura_http_metrics_available 1
fartura_postgres_up 1
fartura_redis_up 1
fartura_messenger_async_messages 0
fartura_messenger_failed_messages 0
fartura_http_responses_total{status_class="5xx"} 0
METRICS

if sh "$CHECKER" "$TMP_DIR/unavailable.prom" >/dev/null 2>&1; then
  printf '%s\n' 'Expected unavailable queue metrics to fail closed.' >&2
  exit 1
fi

cat > "$TMP_DIR/malformed.prom" <<'METRICS'
fartura_messenger_queue_metrics_available 1
fartura_http_metrics_available 1
fartura_postgres_up 1
fartura_redis_up 1
fartura_messenger_async_messages 0
fartura_messenger_failed_messages 0
fartura_http_responses_total{status_class="5xx"} not-a-number
METRICS

if sh "$CHECKER" "$TMP_DIR/malformed.prom" >/dev/null 2>&1; then
  printf '%s\n' 'Expected malformed HTTP counter to fail closed.' >&2
  exit 1
fi

SMOKE="$ROOT/ops/verify-observability.sh"
mkdir "$TMP_DIR/bin"
export OBSERVABILITY_FIXTURE="$TMP_DIR"
export FARTURA_BASE_URL=https://staging.example.test FARTURA_METRICS_TOKEN=synthetic-smoke-bearer
cat > "$TMP_DIR/bin/curl" <<'STUB'
#!/bin/sh
set -eu
[ "$1" = --disable ]
header=''
while [ "$#" -gt 1 ]; do
  case "$1" in
    *"$FARTURA_METRICS_TOKEN"*) exit 1 ;;
    --header) header="$2"; shift ;;
    --output) output="$2"; shift ;;
  esac
  shift
done
case "$1" in
  */health/live|*/health/ready) printf '200' ;;
  */metrics)
    [ "$header" = '@-' ]
    IFS= read -r authorization
    [ "$authorization" = "Authorization: Bearer $FARTURA_METRICS_TOKEN" ]
    cat "$OBSERVABILITY_FIXTURE/${TEST_METRICS_BODY:-healthy}.prom" > "$output"
    printf '%s' "${TEST_METRICS_STATUS:-200}"
    ;;
  *) exit 1 ;;
esac
STUB
chmod +x "$TMP_DIR/bin/curl"
export PATH="$TMP_DIR/bin:$PATH"

sh -x "$SMOKE" > "$TMP_DIR/smoke.out" 2>&1
grep -Fq 'Observability smoke check passed.' "$TMP_DIR/smoke.out"

check_smoke_output_private() {
  if grep -Fq 'synthetic-smoke-bearer' "$TMP_DIR/smoke.out"; then
    printf '%s\n' 'Smoke output exposed the bearer token.' >&2
    exit 1
  fi
}
check_smoke_output_private

check_smoke_failure() {
  if sh -x "$SMOKE" > "$TMP_DIR/smoke.out" 2>&1; then
    printf '%s\n' 'Expected the smoke check to fail.' >&2
    exit 1
  fi
  grep -Fq "$1" "$TMP_DIR/smoke.out"
  check_smoke_output_private
}

TEST_METRICS_STATUS=302 check_smoke_failure 'authenticated /metrics returned HTTP 302'
sed "s/^fartura_redis_up 1$/fartura_redis_up $FARTURA_METRICS_TOKEN/" "$TMP_DIR/healthy.prom" > "$TMP_DIR/private.prom"
TEST_METRICS_BODY=private check_smoke_failure 'fartura_redis_up must be 1 (invalid value)'
FARTURA_METRICS_TOKEN="$(printf 'synthetic-smoke-bearer\r\nX-Injected: synthetic')" \
  check_smoke_failure 'FARTURA_METRICS_TOKEN contains control characters.'

printf '%s\n' 'Observability metrics tests passed.'
