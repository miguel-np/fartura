#!/bin/sh
set -eu

if [ "$#" -ne 1 ] || [ ! -r "$1" ]; then
  printf '%s\n' 'Usage: sh ops/check-observability-metrics.sh METRICS_FILE' >&2
  exit 2
fi

METRICS_FILE="$1"

metric_value() {
  awk -v expected="$1" '$1 == expected { print $2; exit }' "$METRICS_FILE"
}

require_one() {
  name="$1"
  value="$(metric_value "$name")"
  case "$value" in
    1) printf 'OK: %s=1\n' "$name"; return 0 ;;
    0) reason='reported 0' ;;
    '') reason='missing' ;;
    *) reason='invalid value' ;;
  esac
  printf 'ERROR: %s must be 1 (%s).\n' "$name" "$reason" >&2
  return 1
}

require_uint() {
  name="$1"
  value="$(metric_value "$name")"
  case "$value" in
    ''|*[!0-9]*)
      printf 'ERROR: %s is missing or is not an unsigned integer.\n' "$name" >&2
      return 1
      ;;
  esac
  printf 'OK: %s=%s\n' "$name" "$value"
}

require_number() {
  name="$1"
  value="$(metric_value "$name")"
  if ! printf '%s\n' "$value" | awk '$0 ~ /^[0-9]+([.][0-9]+)?([eE][+-]?[0-9]+)?$/ { valid=1 } END { exit !valid }'; then
    printf 'ERROR: %s is missing or is not a finite numeric counter.\n' "$name" >&2
    return 1
  fi
  printf 'OK: %s=%s\n' "$name" "$value"
}

require_one 'fartura_messenger_queue_metrics_available'
require_one 'fartura_http_metrics_available'
require_one 'fartura_postgres_up'
require_one 'fartura_redis_up'
require_uint 'fartura_messenger_async_messages'
require_uint 'fartura_messenger_failed_messages'
require_number 'fartura_http_responses_total{status_class="5xx"}'
