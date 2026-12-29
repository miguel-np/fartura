#!/bin/sh
set -eu
umask 077

ROOT="$FARTURA_ROOT"
CURRENT="$ROOT/current"
BACKUP_DIR="$FARTURA_BACKUP_DIR"
STATE_DIR="$FARTURA_MONITOR_STATE_DIR"
STATE_FILE="$STATE_DIR/http-5xx"
PROJECT="$FARTURA_PROJECT_NAME"
DOMAIN="$FARTURA_DOMAIN"
ALERT_WEBHOOK_URL="${FARTURA_ALERT_WEBHOOK_URL:-}"
ALERT_RECIPIENT="${FARTURA_ALERT_RECIPIENT:-}"
QUEUE_WARN="$FARTURA_ALERT_QUEUE_WARN"
DISK_WARN="$FARTURA_ALERT_DISK_WARN"
BACKUP_MAX_AGE_SECONDS="$FARTURA_ALERT_BACKUP_MAX_AGE"
METRICS_TOKEN="${FARTURA_METRICS_TOKEN:-}"
RUNTIME_ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)"
# shellcheck source=ops/backup-settings.sh
. "$RUNTIME_ROOT/ops/backup-settings.sh"

case "$BACKUP_DIR" in
  /*) ;;
  *) BACKUP_DIR="$CURRENT/$BACKUP_DIR" ;;
esac
unhealthy=0

mkdir -p "$STATE_DIR"

alert() {
  unhealthy=1
  message="$1"
  printf '%s\n' "Fartura alert: $message" >&2
  [ -n "$ALERT_WEBHOOK_URL" ] || return 0
  escaped="$(printf '%s' "$message" | LC_ALL=C tr -d '[:cntrl:]' | sed 's/\\/\\\\/g; s/"/\\"/g')"
  recipient="$(printf '%s' "$ALERT_RECIPIENT" | LC_ALL=C tr -d '[:cntrl:]' | sed 's/\\/\\\\/g; s/"/\\"/g')"
  payload="{\"text\":\"$escaped\",\"recipient\":\"$recipient\"}"
  if response="$(curl --proto '=https' --silent --output /dev/null --write-out '%{http_code}' \
    --max-time 10 -H 'Content-Type: application/json' --data "$payload" "$ALERT_WEBHOOK_URL")"; then
    case "$response" in
      2[0-9][0-9]) return 0 ;;
    esac
  fi
  printf '%s\n' 'Unable to deliver Fartura alert.' >&2
  return 1
}

report() {
  alert "$1" || :
}

[ -n "$DOMAIN" ] || { report "FARTURA_DOMAIN is not configured."; exit 1; }
[ -n "$METRICS_TOKEN" ] || { report "FARTURA_METRICS_TOKEN is not configured."; exit 1; }
[ -L "$CURRENT" ] || { report "current release symlink is missing."; exit 1; }

metrics="$(curl --fail --silent --show-error --max-time 10 -H "Authorization: Bearer $FARTURA_METRICS_TOKEN" "https://$DOMAIN/metrics")" || metrics=""

ready_status="$(curl --silent --output /dev/null --write-out '%{http_code}' --max-time 10 "https://$DOMAIN/health/ready")" || ready_status=000
[ "$ready_status" = "200" ] || report "/health/ready returned HTTP $ready_status."

live_status="$(curl --silent --output /dev/null --write-out '%{http_code}' --max-time 10 "https://$DOMAIN/health/live")" || live_status=000
[ "$live_status" = "200" ] || report "/health/live returned HTTP $live_status."

if [ -n "$metrics" ]; then
  queue_metrics_available="$(printf '%s\n' "$metrics" | awk '$1 == "fartura_messenger_queue_metrics_available" {print $2; exit}')"
  if [ "$queue_metrics_available" != "1" ]; then
    report "Messenger queue metrics are unavailable; queue depth cannot be verified."
  else
    async_messages="$(printf '%s\n' "$metrics" | awk '$1 == "fartura_messenger_async_messages" {print $2; exit}')"
    case "$async_messages" in
      ''|*[!0-9]*) report "Unable to parse Messenger async queue depth." ;;
      *) [ "$async_messages" -lt "$QUEUE_WARN" ] || report "Messenger async queue depth is $async_messages (threshold $QUEUE_WARN)." ;;
    esac

    failed_messages="$(printf '%s\n' "$metrics" | awk '$1 == "fartura_messenger_failed_messages" {print $2; exit}')"
    case "$failed_messages" in
      ''|*[!0-9]*) report "Unable to parse Messenger failed queue depth." ;;
      *) [ "$failed_messages" -eq 0 ] || report "Messenger failed queue contains $failed_messages messages." ;;
    esac
  fi

  postgres_up="$(printf '%s\n' "$metrics" | awk '$1 == "fartura_postgres_up" {print $2; exit}')"
  [ "$postgres_up" = "1" ] || report "PostgreSQL is reported unavailable."

  redis_up="$(printf '%s\n' "$metrics" | awk '$1 == "fartura_redis_up" {print $2; exit}')"
  [ "$redis_up" = "1" ] || report "Redis is reported unavailable."

  http_metrics_available="$(printf '%s\n' "$metrics" | awk '$1 == "fartura_http_metrics_available" {print $2; exit}')"
  if [ "$http_metrics_available" != "1" ]; then
    report "HTTP response metrics are unavailable; new 5xx responses cannot be verified."
  else
    http_5xx="$(printf '%s\n' "$metrics" | awk '$1 == "fartura_http_responses_total{status_class=\"5xx\"}" {print $2; exit}')"
    case "$http_5xx" in
      ''|*[!0-9]*) report "Unable to parse HTTP 5xx counter; previous state was preserved." ;;
      *)
        previous_5xx=0
        [ -f "$STATE_FILE" ] && previous_5xx="$(cat "$STATE_FILE")"
        case "$previous_5xx" in
          ''|*[!0-9]*)
            report "Stored HTTP 5xx counter is invalid; establishing a new baseline."
            printf '%s\n' "$http_5xx" > "$STATE_FILE"
            ;;
          *)
            if [ "$http_5xx" -le "$previous_5xx" ] || alert "HTTP 5xx counter increased from $previous_5xx to $http_5xx."; then
              printf '%s\n' "$http_5xx" > "$STATE_FILE"
            fi
            ;;
        esac
        ;;
    esac
  fi
else
  report "HTTPS /metrics is unavailable or empty."
fi

if worker_state="$(FARTURA_TOOLCHAIN_HOME="${FARTURA_TOOLCHAIN_HOME:-$ROOT/toolchains}" sh "$RUNTIME_ROOT/scripts/run_hardened_tool.sh" docker-compose --project-name "$PROJECT" --project-directory "$CURRENT" -f "$CURRENT/compose.prod.yaml" ps --status running --services 2>/dev/null)"; then
  printf '%s\n' "$worker_state" | grep -qx 'worker' || report "Messenger worker is not running."
else
  report "Unable to verify worker state with the approved toolchain."
fi

disk_usage="$(df -P "$ROOT" | awk 'NR == 2 {gsub(/%/, "", $5); print $5}')"
case "$disk_usage" in
  ''|*[!0-9]*) report "Unable to determine disk usage for $ROOT." ;;
  *) [ "$disk_usage" -lt "$DISK_WARN" ] || report "Disk usage is $disk_usage% on $ROOT (threshold $DISK_WARN%)." ;;
esac

check_backup() {
  marker="$BACKUP_DIR/last-$1-verified"
  backup_name="$(cat "$marker" 2>/dev/null)" || backup_name=''
  case "$backup_name" in
    *[!a-zA-Z0-9._-]*) backup_name='' ;;
    fartura-*.dump) ;;
    *) backup_name='' ;;
  esac

  dump="$BACKUP_DIR/daily/$backup_name"
  if [ -z "$backup_name" ] || [ ! -s "$dump" ] || [ ! -s "$dump.sha256" ] || ! backup_mtime="$(stat -c '%Y' "$dump")"; then
    report "No verified $1 PostgreSQL backup was found."
    return
  fi

  now="$(date +%s)"
  backup_age=$((now - backup_mtime))
  if [ "$backup_age" -lt 0 ] || [ "$backup_age" -gt "$BACKUP_MAX_AGE_SECONDS" ]; then
    report "Latest verified $1 PostgreSQL backup has an invalid or stale timestamp (age ${backup_age}s)."
  fi
}

check_backup local
if [ -r "$CURRENT/.env" ]; then
  case "$(backup_read_setting FARTURA_BACKUP_REMOTE_ENABLED)" in
    true|1)
      check_backup remote
      # Keep the freshness check active during uploads. Compare the latest results only
      # after the backup job releases its lock, so in-progress transfers do not alert.
      if [ -r "$ROOT/.backup.lock" ]; then
        (
          flock -s -n -E 75 8 || exit "$?"
          local_backup="$(cat "$BACKUP_DIR/last-local-verified" 2>/dev/null)" || exit 0
          remote_backup="$(cat "$BACKUP_DIR/last-remote-verified" 2>/dev/null)" || exit 0
          [ "$local_backup" = "$remote_backup" ]
        ) 8< "$ROOT/.backup.lock" || {
          comparison_status=$?
          if [ "$comparison_status" -ne 75 ]; then
            report "The latest verified local PostgreSQL backup has no verified remote copy."
          fi
        }
      fi
      ;;
    false|0|"") ;;
    *) report "FARTURA_BACKUP_REMOTE_ENABLED must be true, false, 1, or 0." ;;
  esac
else
  report "Unable to verify remote backup configuration."
fi

[ "$unhealthy" -eq 0 ] || exit 1
echo "Fartura monitor completed successfully."
