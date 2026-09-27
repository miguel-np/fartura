#!/bin/sh
set -eu
umask 077

DUMP_FILE="${1:-}"
CONTAINER="fartura-restore-drill-$(date +%s)"
IMAGE="${FARTURA_RESTORE_IMAGE:-postgres:17-alpine}"

[ -n "$DUMP_FILE" ] || { echo "Usage: $0 <custom-format-dump>" >&2; exit 2; }
[ -s "$DUMP_FILE" ] || { echo "Backup file is missing or empty: $DUMP_FILE" >&2; exit 1; }

cleanup() {
  docker rm -f "$CONTAINER" >/dev/null 2>&1 || true
}
trap cleanup EXIT INT TERM

docker run -d --name "$CONTAINER" \
  -e POSTGRES_PASSWORD=restore-drill \
  "$IMAGE" >/dev/null

for attempt in $(seq 1 60); do
  if docker logs "$CONTAINER" 2>&1 | grep -q "PostgreSQL init process complete; ready for start up."; then
    break
  fi
  [ "$attempt" -eq 60 ] && { echo "Restore drill PostgreSQL initialization never completed." >&2; exit 1; }
  sleep 1
done

for attempt in $(seq 1 30); do
  if docker exec "$CONTAINER" psql -U postgres -d postgres -Atqc "SELECT 1" >/dev/null 2>&1; then
    break
  fi
  [ "$attempt" -eq 30 ] && { echo "Restore drill PostgreSQL never became ready." >&2; exit 1; }
  sleep 1
done

docker exec "$CONTAINER" createdb -U postgres restore_drill
docker exec -i "$CONTAINER" pg_restore \
  -U postgres \
  -d restore_drill \
  --exit-on-error \
  --no-owner \
  --no-acl \
  < "$DUMP_FILE"

recipe_table="$(docker exec "$CONTAINER" psql -U postgres -d restore_drill -Atqc "SELECT to_regclass('public.recipe')")"
[ "$recipe_table" = "recipe" ] || { echo "Restore drill did not restore the recipe table." >&2; exit 1; }

echo "Restore drill succeeded for $DUMP_FILE"
