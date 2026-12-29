#!/bin/sh
set -eu
umask 077

ROOT="${FARTURA_ROOT:-/opt/fartura}"
CURRENT="$ROOT/current"
PROJECT="fartura"
RUNTIME_ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)"
# shellcheck source=ops/runtime-images.sh
. "$RUNTIME_ROOT/ops/runtime-images.sh"
BACKUP_NAME="${1:-}"

exec 9>"$ROOT/.release.lock"
flock -s -n 9 || { echo 'A release operation is running.' >&2; exit 1; }
[ -L "$CURRENT" ] || { echo "No current Fartura release is installed." >&2; exit 1; }
[ -f "$CURRENT/.env" ] || { echo "Missing $CURRENT/.env" >&2; exit 1; }
RELEASE="$(readlink -f "$CURRENT")"
FARTURA_IMAGE="fartura:$(basename "$RELEASE")"
export FARTURA_IMAGE
runtime_verify_compose

[ -n "$BACKUP_NAME" ] || { echo "Usage: $0 fartura-YYYYMMDDTHHMMSSZ.dump" >&2; exit 2; }

case "$BACKUP_NAME" in
  fartura-[0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9]T[0-9][0-9][0-9][0-9][0-9][0-9]Z.dump) ;;
  *) echo "Backup name must match fartura-YYYYMMDDTHHMMSSZ.dump." >&2; exit 2 ;;
esac
case "$BACKUP_NAME" in
  */*|*..*) echo "Backup name must not contain path segments." >&2; exit 2 ;;
esac

read_env_value() {
  key="$1"
  sed -n "s/^$key=//p" "$CURRENT/.env" | tail -n 1 | tr -d '\r'
}

REMOTE_BUCKET="$(read_env_value FARTURA_BACKUP_S3_BUCKET)"
REMOTE_ENDPOINT="$(read_env_value FARTURA_BACKUP_S3_ENDPOINT)"
REMOTE_PREFIX="$(read_env_value FARTURA_BACKUP_S3_PREFIX)"
REMOTE_ACCESS_KEY="$(read_env_value FARTURA_BACKUP_S3_ACCESS_KEY_ID)"
REMOTE_SECRET_KEY="$(read_env_value FARTURA_BACKUP_S3_SECRET_ACCESS_KEY)"
MEDIA_BUCKET="$(read_env_value AWS_S3_BUCKET)"

[ -n "$REMOTE_BUCKET" ] || { echo "FARTURA_BACKUP_S3_BUCKET is missing." >&2; exit 1; }
[ -n "$REMOTE_ENDPOINT" ] || { echo "FARTURA_BACKUP_S3_ENDPOINT is missing." >&2; exit 1; }
[ -n "$REMOTE_ACCESS_KEY" ] || { echo "FARTURA_BACKUP_S3_ACCESS_KEY_ID is missing." >&2; exit 1; }
[ -n "$REMOTE_SECRET_KEY" ] || { echo "FARTURA_BACKUP_S3_SECRET_ACCESS_KEY is missing." >&2; exit 1; }
case "$REMOTE_ENDPOINT" in
  https://*) ;;
  *) echo "FARTURA_BACKUP_S3_ENDPOINT must use HTTPS." >&2; exit 1 ;;
esac
case "$REMOTE_BUCKET" in
  *[!a-z0-9.-]*|"") echo "FARTURA_BACKUP_S3_BUCKET must be a valid lowercase bucket name." >&2; exit 1 ;;
esac
[ -z "$MEDIA_BUCKET" ] || [ "$REMOTE_BUCKET" != "$MEDIA_BUCKET" ] || {
  echo "The PostgreSQL backup bucket must be separate from the media bucket." >&2
  exit 1
}
[ -n "$REMOTE_PREFIX" ] || REMOTE_PREFIX="postgres/daily"
case "$REMOTE_PREFIX" in
  /*|*..*|*[!a-zA-Z0-9._/-]*) echo "FARTURA_BACKUP_S3_PREFIX contains an unsupported path." >&2; exit 1 ;;
esac
REMOTE_PREFIX="${REMOTE_PREFIX%/}"
REMOTE_KEY="$REMOTE_PREFIX/$BACKUP_NAME"
REMOTE_URI="s3://$REMOTE_BUCKET/$REMOTE_KEY"

TEMP_DIR="$(mktemp -d "$ROOT/restore-remote.XXXXXX")"
cleanup() {
  rm -rf "$TEMP_DIR"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

HARDENED_REPORT_DIR="$TEMP_DIR/scan"
export HARDENED_REPORT_DIR
runtime_scan postgres aws
runtime_verify_scan_identity postgres aws
POSTGRES_ID="$(runtime_image_id "$RUNTIME_POSTGRES")"
remote_aws() {
  runtime_verify_scan_identity aws
  runtime_compose --profile backup run --rm --no-deps --pull never \
    --volume "$TEMP_DIR:/restore" \
    backup-cli "$@"
}

remote_aws s3 cp "$REMOTE_URI" "/restore/$BACKUP_NAME" \
  --endpoint-url "$REMOTE_ENDPOINT" --only-show-errors
remote_aws s3 cp "$REMOTE_URI.sha256" "/restore/$BACKUP_NAME.sha256" \
  --endpoint-url "$REMOTE_ENDPOINT" --only-show-errors

(
  cd "$TEMP_DIR"
  sha256sum --check "$BACKUP_NAME.sha256"
)

docker run --rm --pull never --network none \
  -v "$TEMP_DIR/$BACKUP_NAME:/restore.dump:ro" \
  "$POSTGRES_ID" \
  pg_restore --list /restore.dump >/dev/null

echo "Remote dump and SHA-256 verified. Starting isolated restore drill."
sh "$CURRENT/ops/restore-drill.sh" "$TEMP_DIR/$BACKUP_NAME"
