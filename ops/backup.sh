#!/bin/sh
set -eu
umask 077

ROOT="${FARTURA_ROOT:-/opt/fartura}"
CURRENT="$ROOT/current"
BACKUP_DIR="${FARTURA_BACKUP_DIR:-$ROOT/backups}"
PROJECT="fartura"
RUNTIME_ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)"
# shellcheck source=ops/runtime-images.sh
. "$RUNTIME_ROOT/ops/runtime-images.sh"
# shellcheck source=ops/backup-settings.sh
. "$RUNTIME_ROOT/ops/backup-settings.sh"
TIMESTAMP="$(date -u +%Y%m%dT%H%M%SZ)"
BACKUP_FILE="$BACKUP_DIR/daily/fartura-$TIMESTAMP.dump"
BACKUP_NAME="$(basename "$BACKUP_FILE")"

VERIFY_DIR=""
REPORT_DIR=""
DUMP_TMP=""
STATUS_TMP=""
cleanup_verify() {
  [ -z "$VERIFY_DIR" ] || [ ! -d "$VERIFY_DIR" ] || rm -rf "$VERIFY_DIR"
  [ -z "$REPORT_DIR" ] || rm -rf "$REPORT_DIR"
  [ -z "$DUMP_TMP" ] || rm -f "$DUMP_TMP"
  [ -z "$STATUS_TMP" ] || rm -f "$STATUS_TMP"
}
trap cleanup_verify EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

exec 9>"$ROOT/.release.lock"
flock -s -n 9 || { echo 'A release operation is running.' >&2; exit 1; }
exec 8>"$ROOT/.backup.lock"
flock -n 8 || { echo 'Another backup is running.' >&2; exit 1; }
[ -L "$CURRENT" ] || { echo "No current release is available." >&2; exit 1; }
[ -f "$CURRENT/.env" ] || { echo "Missing $CURRENT/.env" >&2; exit 1; }
RELEASE="$(readlink -f "$CURRENT")"
FARTURA_IMAGE="fartura:$(basename "$RELEASE")"
export FARTURA_IMAGE
runtime_verify_compose

case "$BACKUP_DIR" in
  /*) ;;
  *) BACKUP_DIR="$CURRENT/$BACKUP_DIR"; BACKUP_FILE="$BACKUP_DIR/daily/fartura-$TIMESTAMP.dump" ;;
esac
BACKUP_NAME="$(basename "$BACKUP_FILE")"
mkdir -p "$BACKUP_DIR/daily"

cd "$CURRENT"
REPORT_DIR="$(mktemp -d "$BACKUP_DIR/.scan.XXXXXX")"
HARDENED_REPORT_DIR="$REPORT_DIR"
export HARDENED_REPORT_DIR
runtime_verify_running database "$RUNTIME_POSTGRES"
POSTGRES_ID="$(runtime_image_id "$RUNTIME_POSTGRES")"

for attempt in $(seq 1 30); do
  if runtime_compose exec -T database sh -c 'pg_isready -U "$POSTGRES_USER" -d "$POSTGRES_DB"' >/dev/null 2>&1; then
    break
  fi
  [ "$attempt" -eq 30 ] && { echo "PostgreSQL did not become ready for backup." >&2; exit 1; }
  sleep 1
done

runtime_verify_running database "$RUNTIME_POSTGRES"
DUMP_TMP="$(mktemp "$BACKUP_DIR/daily/.dump.XXXXXX")"
runtime_compose exec -T database sh -c \
  'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" --format=custom --no-owner --no-acl' \
  > "$DUMP_TMP"

[ -s "$DUMP_TMP" ] || { echo "Backup is empty." >&2; exit 1; }
# Publish the complete dump without replacing an earlier backup.
ln "$DUMP_TMP" "$BACKUP_FILE"
rm -f "$DUMP_TMP"
DUMP_TMP=''

(
  cd "$BACKUP_DIR/daily"
  sha256sum "$BACKUP_NAME" > "$BACKUP_NAME.sha256"
)

# Preserve the completed dump and checksum even when fresh scanning fails.
# No verification container, remote transfer or retention runs until the scan succeeds.
runtime_scan postgres
runtime_verify_scan_identity postgres
[ "$(runtime_image_id "$RUNTIME_POSTGRES")" = "$POSTGRES_ID" ]
docker run --rm --pull never --network none \
  -v "$BACKUP_FILE:/restore.dump:ro" \
  "$POSTGRES_ID" \
  pg_restore --list /restore.dump >/dev/null

# Publish the successful backup name only after the corresponding checks pass.
record_verified_backup() {
  STATUS_TMP="$(mktemp "$BACKUP_DIR/.verified.XXXXXX")"
  printf '%s\n' "$BACKUP_NAME" > "$STATUS_TMP"
  mv -fT "$STATUS_TMP" "$BACKUP_DIR/$1"
  STATUS_TMP=''
}

record_verified_backup last-local-verified
REMOTE_ENABLED="$(backup_read_setting FARTURA_BACKUP_REMOTE_ENABLED)"
case "$REMOTE_ENABLED" in
  true|1)
    REMOTE_BUCKET="$(backup_read_setting FARTURA_BACKUP_S3_BUCKET)"
    REMOTE_ENDPOINT="$(backup_read_setting FARTURA_BACKUP_S3_ENDPOINT)"
    REMOTE_PREFIX="$(backup_read_setting FARTURA_BACKUP_S3_PREFIX)"
    REMOTE_ACCESS_KEY="$(backup_read_setting FARTURA_BACKUP_S3_ACCESS_KEY_ID)"
    REMOTE_SECRET_KEY="$(backup_read_setting FARTURA_BACKUP_S3_SECRET_ACCESS_KEY)"
    MEDIA_BUCKET="$(backup_read_setting AWS_S3_BUCKET)"

    [ -n "$REMOTE_BUCKET" ] || { echo "Remote backup enabled but FARTURA_BACKUP_S3_BUCKET is missing." >&2; exit 1; }
    [ -n "$REMOTE_ENDPOINT" ] || { echo "Remote backup enabled but FARTURA_BACKUP_S3_ENDPOINT is missing." >&2; exit 1; }
    [ -n "$REMOTE_ACCESS_KEY" ] || { echo "Remote backup enabled but FARTURA_BACKUP_S3_ACCESS_KEY_ID is missing." >&2; exit 1; }
    [ -n "$REMOTE_SECRET_KEY" ] || { echo "Remote backup enabled but FARTURA_BACKUP_S3_SECRET_ACCESS_KEY is missing." >&2; exit 1; }
    [ -n "$REMOTE_PREFIX" ] || REMOTE_PREFIX="postgres/daily"

    case "$REMOTE_BUCKET" in
      *[!a-z0-9.-]*|"") echo "FARTURA_BACKUP_S3_BUCKET must be a valid lowercase S3-compatible bucket name." >&2; exit 1 ;;
    esac
    case "$REMOTE_ENDPOINT" in
      https://*) ;;
      *) echo "FARTURA_BACKUP_S3_ENDPOINT must use HTTPS." >&2; exit 1 ;;
    esac
    case "$REMOTE_PREFIX" in
      /*|*..*|*[!a-zA-Z0-9._/-]*) echo "FARTURA_BACKUP_S3_PREFIX contains an unsupported path." >&2; exit 1 ;;
    esac
    [ -z "$MEDIA_BUCKET" ] || [ "$REMOTE_BUCKET" != "$MEDIA_BUCKET" ] || {
      echo "The PostgreSQL backup bucket must be separate from the media bucket." >&2
      exit 1
    }

    REMOTE_PREFIX="${REMOTE_PREFIX%/}"
    REMOTE_KEY="$REMOTE_PREFIX/$BACKUP_NAME"
    REMOTE_URI="s3://$REMOTE_BUCKET/$REMOTE_KEY"
    LOCAL_CHECKSUM="$(sha256sum "$BACKUP_FILE" | awk '{print $1}')"
    LOCAL_SIZE="$(wc -c < "$BACKUP_FILE" | tr -d '[:space:]')"
    VERIFY_DIR="$(mktemp -d "$BACKUP_DIR/.remote-verify.XXXXXX")"

    runtime_scan aws
    runtime_verify_scan_identity aws
    remote_aws() {
      runtime_verify_scan_identity aws
      runtime_compose --profile backup run --rm --no-deps --pull never \
        --volume "$BACKUP_DIR/daily:/backups/daily:ro" \
        --volume "$VERIFY_DIR:/remote-verify" \
        backup-cli "$@"
    }

    remote_aws s3 cp "/backups/daily/$BACKUP_NAME" "$REMOTE_URI" \
      --endpoint-url "$REMOTE_ENDPOINT" --only-show-errors --metadata "sha256=$LOCAL_CHECKSUM"
    remote_aws s3 cp "/backups/daily/$BACKUP_NAME.sha256" "$REMOTE_URI.sha256" \
      --endpoint-url "$REMOTE_ENDPOINT" --only-show-errors

    # Verify the actual remote bytes, not only user-supplied object metadata.
    remote_aws s3 cp "$REMOTE_URI" "/remote-verify/$BACKUP_NAME" \
      --endpoint-url "$REMOTE_ENDPOINT" --only-show-errors
    remote_aws s3 cp "$REMOTE_URI.sha256" "/remote-verify/$BACKUP_NAME.sha256" \
      --endpoint-url "$REMOTE_ENDPOINT" --only-show-errors
    (
      cd "$VERIFY_DIR"
      sha256sum --check "$BACKUP_NAME.sha256"
    )
    REMOTE_CHECKSUM="$(sha256sum "$VERIFY_DIR/$BACKUP_NAME" | awk '{print $1}')"
    REMOTE_SIZE="$(wc -c < "$VERIFY_DIR/$BACKUP_NAME" | tr -d '[:space:]')"

    [ "$REMOTE_SIZE" = "$LOCAL_SIZE" ] || {
      echo "Remote backup verification failed: downloaded object size differs from the local dump." >&2
      exit 1
    }
    [ "$REMOTE_CHECKSUM" = "$LOCAL_CHECKSUM" ] || {
      echo "Remote backup verification failed: downloaded object SHA-256 differs from the local dump." >&2
      exit 1
    }
    rm -rf "$VERIFY_DIR"
    VERIFY_DIR=""
    record_verified_backup last-remote-verified
    echo "Remote backup uploaded and verified: s3://$REMOTE_BUCKET/$REMOTE_KEY ($REMOTE_SIZE bytes)."
    ;;
  false|0|"")
    echo "WARNING: off-host backup is disabled; only the local copy was created." >&2
    ;;
  *)
    echo "FARTURA_BACKUP_REMOTE_ENABLED must be true, false, 1, or 0." >&2
    exit 1
    ;;
esac

# Apply local retention only after remote upload (when enabled) has succeeded.
find "$BACKUP_DIR/daily" -type f -name 'fartura-*.dump' -printf '%T@ %p\n' \
  | sort -nr | tail -n +15 | cut -d' ' -f2- | xargs -r rm -f
find "$BACKUP_DIR/daily" -type f -name 'fartura-*.dump.sha256' -printf '%T@ %p\n' \
  | sort -nr | tail -n +15 | cut -d' ' -f2- | xargs -r rm -f

echo "Backup created and validated locally: $BACKUP_FILE"
