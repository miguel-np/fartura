#!/bin/sh
set -eu
umask 077
ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/../.." && pwd)"
COMPOSE="${COMPOSE_BINARY:?A verified Compose executable is required}"
REPORTS="${HARDENED_REPORT_DIR:?Scan reports are required}"
PROJECT="fartura-compose-proof-$$"
TMP="$(mktemp -d)"
started=0

compose() {
  sh "$ROOT/scripts/run_hardened_tool.sh" docker-compose --project-name "$PROJECT" --project-directory "$ROOT" -f "$ROOT/compose.yaml" "$@"
}
cleanup() {
  [ "$started" -eq 0 ] || compose down -v --remove-orphans >/dev/null 2>&1 || true
  rm -rf "$TMP"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
checksum="$(cat "$REPORTS/compose.sha256")"
printf '%s  %s\n' "$checksum" "$COMPOSE" | sha256sum --check
[ "$(sh "$ROOT/scripts/resolve_hardened_tool.sh" docker-compose)" = "$COMPOSE" ]
sh "$ROOT/scripts/run_hardened_tool.sh" docker-compose version | grep -Fx 'Docker Compose version v5.8.1-fartura.1'
compose config --format json > "$TMP/dev.json"
python3 - "$TMP/dev.json" <<'PY'
import json
import sys
with open(sys.argv[1], encoding="utf-8") as file:
    services = json.load(file)["services"]
expected = {"database": "fartura-hardened-postgres:17.12-r1", "redis": "fartura-hardened-redis:7.4.12-r1"}
assert set(services) == set(expected)
for service, image in expected.items():
    assert services[service]["image"] == image
    assert services[service]["pull_policy"] == "never"
PY
started=1
compose up -d --no-build --pull never --wait --wait-timeout 120 database redis
for pair in database:postgres redis:redis; do
  service="${pair%:*}"; scan_name="${pair#*:}"
  container="$(compose ps --status running -q "$service")"
  test -n "$container"
  expected="$(cat "$REPORTS/$scan_name.image-id")"
  test "$(docker inspect --format '{{.Image}}' "$container")" = "$expected"
done
test "$(compose exec -T database psql -U fartura -d fartura -Atqc 'SELECT 1')" = 1
test "$(compose exec -T redis redis-cli ping)" = PONG
compose down -v --remove-orphans
started=0
printf '%s  %s\n' "$checksum" "$COMPOSE" | sha256sum --check
echo HARDENED_COMPOSE_NATIVE_STACK_OK
