#!/bin/sh
set -eu
umask 077

ROOT="${FARTURA_ROOT:-/opt/fartura}"
CURRENT="$ROOT/current"
BACKUP_DIR="${FARTURA_BACKUP_DIR:-$ROOT/backups}"
PROJECT="fartura"
TIMESTAMP="$(date -u +%Y%m%dT%H%M%SZ)"
BACKUP_FILE="$BACKUP_DIR/daily/fartura-$TIMESTAMP.dump"

[ -L "$CURRENT" ] || { echo "No current release is available." >&2; exit 1; }
[ -f "$CURRENT/.env" ] || { echo "Missing $CURRENT/.env" >&2; exit 1; }

mkdir -p "$BACKUP_DIR/daily"

cd "$CURRENT"
docker compose --project-name "$PROJECT" -f compose.prod.yaml up -d database

for attempt in $(seq 1 30); do
  if docker compose --project-name "$PROJECT" -f compose.prod.yaml exec -T database sh -c 'pg_isready -U "$POSTGRES_USER" -d "$POSTGRES_DB"' >/dev/null 2>&1; then
    break
  fi
  [ "$attempt" -eq 30 ] && { echo "PostgreSQL did not become ready for backup." >&2; exit 1; }
  sleep 1
done

docker compose --project-name "$PROJECT" -f compose.prod.yaml exec -T database sh -c \
  'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" --format=custom --no-owner --no-acl' \
  > "$BACKUP_FILE"

[ -s "$BACKUP_FILE" ] || { rm -f "$BACKUP_FILE"; echo "Backup is empty." >&2; exit 1; }

sha256sum "$BACKUP_FILE" > "$BACKUP_FILE.sha256"

docker run --rm \
  -v "$BACKUP_FILE:/restore.dump:ro" \
  postgres:17-alpine \
  pg_restore --list /restore.dump >/dev/null

find "$BACKUP_DIR/daily" -type f -name 'fartura-*.dump' -printf '%T@ %p\n' \
  | sort -nr | tail -n +15 | cut -d' ' -f2- | xargs -r rm -f
find "$BACKUP_DIR/daily" -type f -name 'fartura-*.dump.sha256' -printf '%T@ %p\n' \
  | sort -nr | tail -n +15 | cut -d' ' -f2- | xargs -r rm -f

echo "Backup created: $BACKUP_FILE"
