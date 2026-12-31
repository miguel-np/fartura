#!/bin/sh
set -eu

ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/../.." && pwd)"
fixture="$(mktemp -d)"
trap 'rm -rf "$fixture"' EXIT

mkdir -p "$fixture/bin" "$fixture/scripts" "$fixture/ops" "$fixture/backups/daily"
cp "$ROOT/ops/monitor-production.sh" "$ROOT/ops/backup-settings.sh" "$fixture/ops/"
ln -s "$fixture" "$fixture/current"
: > "$fixture/.backup.lock"
cat > "$fixture/scripts/run_hardened_tool.sh" <<'STUB'
printf '%s\n' "${TEST_WORKER_SERVICE-worker}"
STUB

cat > "$fixture/bin/curl" <<'STUB'
#!/bin/sh
payload=''
while [ "$#" -gt 1 ]; do
  if [ "$1" = --data ]; then
    payload="$2"
    shift
  fi
  shift
done
url="$1"
case "$url" in
  */metrics)
    [ "${TEST_METRICS_AVAILABLE:-1}" = 1 ] || exit 7
    cat <<METRICS
fartura_messenger_queue_metrics_available 1
fartura_http_metrics_available ${TEST_REDIS_AVAILABLE:-1}
fartura_postgres_up 1
fartura_redis_up ${TEST_REDIS_AVAILABLE:-1}
fartura_messenger_async_messages 0
fartura_messenger_failed_messages 0
METRICS
    if [ "${TEST_REDIS_AVAILABLE:-1}" = 1 ]; then
      printf 'fartura_http_responses_total{status_class="5xx"} %s\n' "${TEST_HTTP_5XX:-0}"
    fi
    ;;
  */health/ready)
    if [ "${TEST_REDIS_AVAILABLE:-1}" = 1 ]; then printf '200'; else printf '503'; fi
    ;;
  */health/live) printf '200' ;;
  */webhook)
    printf '%s\n' "$payload" >> "$FARTURA_ROOT/webhook-received"
    printf '%s' "${TEST_WEBHOOK_STATUS:-204}"
    ;;
  *) exit 1 ;;
esac
STUB
printf '%s\n' '#!/bin/sh' 'printf "Filesystem 1024-blocks Used Available Capacity Mounted on\nfixture 100 1 99 1%% /\n"' > "$fixture/bin/df"
chmod +x "$fixture/bin/curl" "$fixture/bin/df"
export PATH="$fixture/bin:$PATH"
export FARTURA_ROOT="$fixture" FARTURA_BACKUP_DIR=backups FARTURA_MONITOR_STATE_DIR="$fixture/state"
export FARTURA_PROJECT_NAME=fartura FARTURA_DOMAIN=example.test FARTURA_METRICS_TOKEN=fixture-token
export FARTURA_ALERT_WEBHOOK_URL=https://example.test/webhook FARTURA_ALERT_RECIPIENT=fixture
export FARTURA_ALERT_QUEUE_WARN=100 FARTURA_ALERT_DISK_WARN=85 FARTURA_ALERT_BACKUP_MAX_AGE=93600

check_failure() {
  if sh "$fixture/ops/monitor-production.sh" >"$fixture/output" 2>&1; then
    echo "Expected monitor to fail for: $1" >&2
    exit 1
  fi
  grep -F "$1" "$fixture/output" >/dev/null || { cat "$fixture/output"; exit 1; }
}

dump_name=fartura-fixture.dump
dump="$fixture/backups/daily/$dump_name"
printf 'dump\n' > "$dump"
printf 'checksum\n' > "$dump.sha256"
printf 'FARTURA_BACKUP_REMOTE_ENABLED=false\n' > "$fixture/.env"
check_failure 'No verified local PostgreSQL backup was found.'
printf '%s\n' "$dump_name" > "$fixture/backups/last-local-verified"
sh "$fixture/ops/monitor-production.sh" >/dev/null

printf 'FARTURA_BACKUP_REMOTE_ENABLED=true\n' > "$fixture/.env"
check_failure 'No verified remote PostgreSQL backup was found.'
remote_dump=fartura-old-remote.dump
cp "$dump" "$fixture/backups/daily/$remote_dump"
cp "$dump.sha256" "$fixture/backups/daily/$remote_dump.sha256"
touch -d '28 hours ago' "$fixture/backups/daily/$remote_dump"
printf '%s\n' "$remote_dump" > "$fixture/backups/last-remote-verified"
check_failure 'Latest verified remote PostgreSQL backup has an invalid or stale timestamp'
touch "$fixture/backups/daily/$remote_dump"
check_failure 'The latest verified local PostgreSQL backup has no verified remote copy.'
(
  flock -x 8
  sh "$fixture/ops/monitor-production.sh" >/dev/null
) 8< "$fixture/.backup.lock"
printf '%s\n' "$dump_name" > "$fixture/backups/last-remote-verified"
sh "$fixture/ops/monitor-production.sh" >/dev/null

export TEST_HTTP_5XX=2 TEST_WEBHOOK_STATUS=302
check_failure 'Unable to deliver Fartura alert.'
test "$(cat "$fixture/state/http-5xx")" = 0

export TEST_WEBHOOK_STATUS=204
check_failure 'HTTP 5xx counter increased from 0 to 2.'
test "$(cat "$fixture/state/http-5xx")" = 2
sh "$fixture/ops/monitor-production.sh" >/dev/null

export TEST_HTTP_5XX=invalid
check_failure 'Unable to parse HTTP 5xx counter'
test "$(cat "$fixture/state/http-5xx")" = 2

export TEST_HTTP_5XX=2
: > "$fixture/webhook-received"
TEST_WORKER_SERVICE='' check_failure 'Messenger worker is not running.'
TEST_REDIS_AVAILABLE=0 check_failure 'Redis is reported unavailable.'
test "$(cat "$fixture/state/http-5xx")" = 2
grep -Fxq '{"text":"Messenger worker is not running.","recipient":"fixture"}' "$fixture/webhook-received"
grep -Fxq '{"text":"/health/ready returned HTTP 503.","recipient":"fixture"}' "$fixture/webhook-received"
grep -Fxq '{"text":"Redis is reported unavailable.","recipient":"fixture"}' "$fixture/webhook-received"
grep -Fxq '{"text":"HTTP response metrics are unavailable; new 5xx responses cannot be verified.","recipient":"fixture"}' "$fixture/webhook-received"

export TEST_METRICS_AVAILABLE=0
printf 'missing.dump\n' > "$fixture/backups/last-remote-verified"
check_failure 'HTTPS /metrics is unavailable or empty.'
grep -F 'No verified remote PostgreSQL backup was found.' "$fixture/output" >/dev/null
grep -Fxq '{"text":"HTTPS /metrics is unavailable or empty.","recipient":"fixture"}' "$fixture/webhook-received"

unset TEST_METRICS_AVAILABLE
printf '%s\n' "$dump_name" > "$fixture/backups/last-remote-verified"
: > "$fixture/webhook-received"
sh "$fixture/ops/monitor-production.sh" >/dev/null
test ! -s "$fixture/webhook-received"

echo 'Production monitor tests passed.'
