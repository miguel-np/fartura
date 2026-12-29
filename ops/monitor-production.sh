#!/bin/sh
set -eu

ROOT="$FARTURA_ROOT"
CURRENT="$ROOT/current"
BACKUP_DIR="$FARTURA_BACKUP_DIR"
STATE_DIR="$FARTURA_MONITOR_STATE_DIR"
STATE_FILE="$STATE_DIR/http-5xx"
PROJECT="$FARTURA_PROJECT_NAME"
DOMAIN="$FARTURA_DOMAIN"
ALERT_WEBHOOK_URL="$FARTURA_ALERT_WEBHOOK_URL"
ALERT_RECIPIENT="$FARTURA_ALERT_RECIPIENT"
QUEUE_WARN="$FARTURA_ALERT_QUEUE_WARN"
DISK_WARN="$FARTURA_ALERT_DISK_WARN"
BACKUP_MAX_AGE_SECONDS="$FARTURA_ALERT_BACKUP_MAX_AGE"
METRICS_TOKEN="$FARTURA_METRICS_TOKEN"

mkdir -p "$STATE_DIR"

alert() {
  message="$1"
  printf '%s\n' "Fartura alert: $message" >&2
  [ -n "$ALERT_WEBHOOK_URL" ] || return 0
  escaped="$(printf '%s' "$message" | sed 's/\\/\\\\/g; s/"/\\"/g')"
  recipient="$(printf '%s' "$ALERT_RECIPIENT" | sed 's/\\/\\\\/g; s/"/\\"/g')"
  payload="{\"text\":\"$escaped\",\"recipient\":\"$recipient\"}"
  curl --fail --silent --show-error --max-time 10 -H 'Content-Type: application/json' --data "$payload" "$ALERT_WEBHOOK_URL" >/dev/null || printf '%s\n' 'Unable to deliver Fartura alert.' >&2
}

[ -n "$DOMAIN" ] || { alert "FARTURA_DOMAIN is not configured."; exit 1; }
[ -n "$METRICS_TOKEN" ] || { alert "FARTURA_METRICS_TOKEN is not configured."; exit 1; }
[ -L "$CURRENT" ] || { alert "current release symlink is missing."; exit 1; }

metrics="$(curl --fail --silent --show-error --max-time 10 -H "Authorization: Bearer $FARTURA_METRICS_TOKEN" "https://$DOMAIN/metrics")" || { alert "HTTPS /metrics is unavailable."; exit 1; }

ready_status="$(curl --silent --output /dev/null --write-out '%{http_code}' --max-time 10 "https://$DOMAIN/health/ready" || true)"
[ "$ready_status" = "200" ] || alert "/health/ready returned HTTP $ready_status."

live_status="$(curl --silent --output /dev/null --write-out '%{http_code}' --max-time 10 "https://$DOMAIN/health/live" || true)"
[ "$live_status" = "200" ] || alert "/health/live returned HTTP $live_status."

queue_metrics_available="$(printf '%s\n' "$metrics" | awk '$1 == "fartura_messenger_queue_metrics_available" {print $2; exit}')"
if [ "$queue_metrics_available" != "1" ]; then
  alert "Messenger queue metrics are unavailable; queue depth cannot be verified."
else
  async_messages="$(printf '%s\n' "$metrics" | awk '$1 == "fartura_messenger_async_messages" {print $2; exit}')"
  case "$async_messages" in
    ''|*[!0-9]*) alert "Unable to parse Messenger async queue depth." ;;
    *) [ "$async_messages" -lt "$QUEUE_WARN" ] || alert "Messenger async queue depth is $async_messages (threshold $QUEUE_WARN)." ;;
  esac

  failed_messages="$(printf '%s\n' "$metrics" | awk '$1 == "fartura_messenger_failed_messages" {print $2; exit}')"
  case "$failed_messages" in
    ''|*[!0-9]*) alert "Unable to parse Messenger failed queue depth." ;;
    *) [ "$failed_messages" -eq 0 ] || alert "Messenger failed queue contains $failed_messages messages." ;;
  esac
fi

postgres_up="$(printf '%s\n' "$metrics" | awk '$1 == "fartura_postgres_up" {print $2; exit}')"
[ "$postgres_up" = "1" ] || alert "PostgreSQL is reported unavailable."

redis_up="$(printf '%s\n' "$metrics" | awk '$1 == "fartura_redis_up" {print $2; exit}')"
[ "$redis_up" = "1" ] || alert "Redis is reported unavailable."

http_metrics_available="$(printf '%s\n' "$metrics" | awk '$1 == "fartura_http_metrics_available" {print $2; exit}')"
if [ "$http_metrics_available" != "1" ]; then
  alert "HTTP response metrics are unavailable; new 5xx responses cannot be verified."
else
  http_5xx="$(printf '%s\n' "$metrics" | awk '$1 == "fartura_http_responses_total{status_class=\"5xx\"}" {print $2; exit}')"
  case "$http_5xx" in
    ''|*[!0-9]*) alert "Unable to parse HTTP 5xx counter; previous state was preserved." ;;
    *)
      previous_5xx=0
      [ -f "$STATE_FILE" ] && previous_5xx="$(cat "$STATE_FILE")"
      case "$previous_5xx" in
        ''|*[!0-9]*)
          alert "Stored HTTP 5xx counter is invalid; establishing a new baseline."
          printf '%s\n' "$http_5xx" > "$STATE_FILE"
          ;;
        *)
          printf '%s\n' "$http_5xx" > "$STATE_FILE"
          [ "$http_5xx" -le "$previous_5xx" ] || alert "New HTTP 5xx responses detected: $((http_5xx - previous_5xx)) since the previous check."
          ;;
      esac
      ;;
  esac
fi

RUNTIME_ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)"
if worker_state="$(FARTURA_TOOLCHAIN_HOME="${FARTURA_TOOLCHAIN_HOME:-$ROOT/toolchains}" sh "$RUNTIME_ROOT/scripts/run_hardened_tool.sh" docker-compose --project-name "$PROJECT" --project-directory "$CURRENT" -f "$CURRENT/compose.prod.yaml" ps --status running --services 2>/dev/null)"; then
  printf '%s\n' "$worker_state" | grep -qx 'worker' || alert "Messenger worker is not running."
else
  alert "Unable to verify worker state with the approved toolchain."
fi

disk_usage="$(df -P "$ROOT" | awk 'NR == 2 {gsub(/%/, "", $5); print $5}')"
case "$disk_usage" in
  ''|*[!0-9]*) alert "Unable to determine disk usage for $ROOT." ;;
  *) [ "$disk_usage" -lt "$DISK_WARN" ] || alert "Disk usage is $disk_usage% on $ROOT (threshold $DISK_WARN%)." ;;
esac

latest_backup="$(find "$BACKUP_DIR" -type f -name 'fartura-*.dump' -printf '%T@ %p\n' 2>/dev/null | sort -nr | head -n 1 | cut -d' ' -f2- || true)"
if [ -z "$latest_backup" ]; then
  alert "No daily PostgreSQL backup was found."
else
  backup_mtime="$(stat -c '%Y' "$latest_backup")"
  now="$(date +%s)"
  backup_age=$((now - backup_mtime))
  [ "$backup_age" -le "$BACKUP_MAX_AGE_SECONDS" ] || alert "Latest PostgreSQL backup is $((backup_age / 3600))h old."
fi

echo "Fartura production monitor completed."
