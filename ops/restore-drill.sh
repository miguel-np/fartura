#!/bin/sh
set -eu
umask 077

DUMP_FILE="${1:-}"
EXPECTED_RECIPE_SLUG="${2:-}"
STARTED_AT="$(date +%s)"
CONTAINER="fartura-restore-drill-$(date +%s)-$$"
RUNTIME_ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)"
# shellcheck source=ops/runtime-images.sh
. "$RUNTIME_ROOT/ops/runtime-images.sh"

[ "$#" -le 2 ] && [ -n "$DUMP_FILE" ] || { echo "Usage: $0 <custom-format-dump> [expected-fixture-slug]" >&2; exit 2; }
[ -s "$DUMP_FILE" ] || { echo "Backup file is missing or empty: $DUMP_FILE" >&2; exit 1; }

IMAGE="$(runtime_image_id "$RUNTIME_POSTGRES")"
case "${FARTURA_RESTORE_IMAGE:-$RUNTIME_POSTGRES}" in
  "$RUNTIME_POSTGRES"|"$IMAGE") ;;
  *) echo 'Only the approved PostgreSQL image can be used.' >&2; exit 1 ;;
esac
REPORT_DIR="$(mktemp -d)"
HARDENED_REPORT_DIR="$REPORT_DIR"
export HARDENED_REPORT_DIR
created=0
cleanup() {
  [ "$created" -eq 0 ] || docker rm -fv "$CONTAINER" >/dev/null 2>&1 || true
  rm -rf "$REPORT_DIR"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
runtime_scan postgres
runtime_verify_scan_identity postgres
[ "$(runtime_image_id "$RUNTIME_POSTGRES")" = "$IMAGE" ]

docker run -d --pull never --network none --name "$CONTAINER" \
  -e POSTGRES_PASSWORD=restore-drill \
  "$IMAGE" >/dev/null
created=1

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

verified="$(docker exec -i "$CONTAINER" psql -U postgres -d restore_drill -v ON_ERROR_STOP=1 \
  -v expected_slug="$EXPECTED_RECIPE_SLUG" -At <<'SQL'
SELECT NOT EXISTS (
    SELECT 1
    FROM recipe
    LEFT JOIN app_user ON app_user.id = recipe.author_id
    WHERE app_user.id IS NULL
) AND (
    :'expected_slug' = '' OR EXISTS (
        SELECT 1
        FROM recipe
        JOIN app_user ON app_user.id = recipe.author_id
        JOIN recipe_version ON recipe_version.recipe_id = recipe.id
        JOIN recipe_ingredient ON recipe_ingredient.version_id = recipe_version.id
        JOIN recipe_step ON recipe_step.version_id = recipe_version.id
        WHERE recipe.slug = :'expected_slug'
    )
);
SQL
)"
[ "$verified" = "t" ] || { echo "Restore drill failed its recipe data checks." >&2; exit 1; }

echo "PostgreSQL restore drill completed in $(($(date +%s) - STARTED_AT)) seconds."
