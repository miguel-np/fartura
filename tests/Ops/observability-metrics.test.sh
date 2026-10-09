#!/bin/sh
set -eu

ROOT="$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)"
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
grep -q 'Observability' "$TMP_DIR/healthy.out" && {
  printf '%s\n' 'Unexpected success output.' >&2
  exit 1
} || true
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
  printf '%s\n' 'Expected missing queue metrics to fail closed.' >&2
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

printf '%s\n' 'Observability metrics tests passed.'
