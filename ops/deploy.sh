#!/bin/sh
set -eu
umask 077

ROOT="${FARTURA_ROOT:-/opt/fartura}"
REPOSITORY="${FARTURA_REPOSITORY:-$ROOT/repository}"
RELEASES="$ROOT/releases"
CURRENT="$ROOT/current"
PREVIOUS="$ROOT/previous"
BACKUPS="$ROOT/backups"
SHA="${1:-}"
PROJECT="fartura"

case "$SHA" in *[!0-9a-f]*|'') echo 'Invalid commit SHA.' >&2; exit 2 ;; esac
[ "${#SHA}" -eq 40 ] || { echo 'Expected a 40-character main commit SHA.' >&2; exit 2; }
[ -f "$ROOT/.env" ] || { echo "Missing $ROOT/.env" >&2; exit 1; }
[ -d "$REPOSITORY/.git" ] || { echo "Missing repository clone at $REPOSITORY" >&2; exit 1; }
mkdir -p "$RELEASES" "$BACKUPS"
exec 9>"$ROOT/.release.lock"
flock -n 9 || { echo 'Another release operation is running.' >&2; exit 1; }

git -C "$REPOSITORY" fetch --prune origin main
git -C "$REPOSITORY" cat-file -e "$SHA^{commit}"
git -C "$REPOSITORY" merge-base --is-ancestor "$SHA" origin/main
git -C "$REPOSITORY" cat-file -e "$SHA:ops/runtime-images.sh" || {
  echo 'The requested release predates the hardened runtime policy.' >&2; exit 1;
}
git -C "$REPOSITORY" cat-file -e "$SHA:scripts/resolve_hardened_tool.sh" || {
  echo 'The requested release predates the verified toolchain policy.' >&2; exit 1;
}

RELEASE="$RELEASES/$SHA"
if [ -e "$RELEASE" ]; then
  [ "$(git -C "$RELEASE" rev-parse HEAD)" = "$SHA" ] || exit 1
  [ -z "$(git -C "$RELEASE" status --porcelain --untracked-files=all)" ] || {
    echo 'Existing release has uncommitted modifications.' >&2; exit 1;
  }
else
  git -C "$REPOSITORY" worktree add --detach "$RELEASE" "$SHA"
fi
ln -sfn "$ROOT/.env" "$RELEASE/.env"
RUNTIME_ROOT="$RELEASE"
# shellcheck source=ops/runtime-images.sh
. "$RUNTIME_ROOT/ops/runtime-images.sh"
FARTURA_IMAGE="fartura:$SHA"
export FARTURA_IMAGE
domain="$(sed -n 's/^FARTURA_DOMAIN=//p' "$RELEASE/.env" | tail -n 1)"
[ -n "$domain" ] || { echo 'FARTURA_DOMAIN must be configured.' >&2; exit 1; }

report_dir="$(mktemp -d "$ROOT/.release-scan.XXXXXX")"
HARDENED_REPORT_DIR="$report_dir"
export HARDENED_REPORT_DIR
switched=0
dump_tmp=''
cleanup() {
  status=$?
  [ -z "$dump_tmp" ] || rm -f "$dump_tmp"
  rm -rf "$report_dir"
  if [ "$status" -ne 0 ] && [ "$switched" -eq 1 ]; then
    echo 'Release did not pass startup checks. No older images were automatically started. Keep the pre-release backup and follow the recovery procedure.' >&2
  fi
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

# Build and verify the project-private toolchain before changing live containers or pointers.
FARTURA_TOOLCHAIN_HOME="${FARTURA_TOOLCHAIN_HOME:-$ROOT/toolchains}"
export FARTURA_TOOLCHAIN_HOME
sh "$RUNTIME_ROOT/scripts/install_hardened_tools.sh"
# Build and scan before changing live containers or release pointers.
runtime_verify_compose
runtime_compose build --pull app web database redis
docker pull "$RUNTIME_AWS"
runtime_scan app caddy postgres redis aws
runtime_verify_scan_identity app caddy postgres redis aws

# On an existing installation, acquire the backup from the already running
# database. Never start a previous/legacy image just to create a backup.
if [ -e "$CURRENT" ] && [ ! -L "$CURRENT" ]; then
  echo 'Current release path must be a symlink.' >&2; exit 1
fi
if [ -L "$CURRENT" ]; then
  old_target="$(readlink -f "$CURRENT")"
  old_sha="$(basename "$old_target")"
  case "$old_target" in "$RELEASES/"*) ;; *) echo 'Invalid current release path.' >&2; exit 1 ;; esac
  old_container="$(sh "$RUNTIME_ROOT/scripts/run_hardened_tool.sh" docker-compose --project-name "$PROJECT" --project-directory "$old_target" -f "$old_target/compose.prod.yaml" ps --status running -q database)"
  [ -n "$old_container" ] || { echo 'Existing database must be running to take a pre-release backup.' >&2; exit 1; }
  timestamp="$(date -u +%Y%m%dT%H%M%SZ)"
  dump_tmp="$(mktemp "$BACKUPS/.pre-$SHA-$timestamp.XXXXXX")"
  docker exec "$old_container" sh -c 'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" --format=custom --no-owner --no-acl' > "$dump_tmp"
  [ -s "$dump_tmp" ]
  postgres_id="$(runtime_image_id "$RUNTIME_POSTGRES")"
  docker run --rm --pull never --network none -v "$dump_tmp:/restore.dump:ro" "$postgres_id" pg_restore --list /restore.dump >/dev/null
  dump="$BACKUPS/pre-$SHA-$timestamp.dump"
  [ ! -e "$dump" ] || { echo 'Pre-release backup already exists.' >&2; exit 1; }
  mv "$dump_tmp" "$dump"
  dump_tmp=''
  [ "$old_sha" = "$SHA" ] || ln -sfn "$old_target" "$PREVIOUS"
else
  existing_database="$(docker volume ls -q --filter "label=com.docker.compose.project=$PROJECT" --filter "label=com.docker.compose.volume=postgres_data")"
  named_database="$(docker volume ls -q --filter "name=^$PROJECT"'_postgres_data$')"
  [ -z "$named_database" ] || existing_database="$named_database"
  [ -z "$existing_database" ] || {
    echo 'Existing PostgreSQL volume without a current release; recover it before deploying.' >&2; exit 1;
  }
fi

runtime_verify_scan_identity app caddy postgres redis aws
ln -sfn "$RELEASE" "$CURRENT"
switched=1
runtime_compose up -d --no-build --pull never --wait --wait-timeout 120 database redis
runtime_verify_running database "$RUNTIME_POSTGRES"
runtime_verify_running redis "$RUNTIME_REDIS"
runtime_compose run --rm --no-deps --pull never app php bin/console doctrine:migrations:migrate --no-interaction
runtime_compose up -d --no-build --pull never --wait --wait-timeout 120 app worker web
runtime_verify_scan_identity app caddy postgres redis aws
runtime_verify_running app "$FARTURA_IMAGE"
runtime_verify_running worker "$FARTURA_IMAGE"
runtime_verify_running web "$RUNTIME_CADDY"

curl --fail --silent --show-error --retry 20 --retry-delay 2 "https://$domain/health/ready" >/dev/null
curl --fail --silent --show-error --retry 5 --retry-delay 2 "https://$domain/" >/dev/null

# Preserve valid previous/current worktrees and do not force-delete local changes.
find "$BACKUPS" -type f -name "pre-*.dump" -printf "%T@ %p\n" | sort -nr | tail -n +8 | cut -d" " -f2- | xargs -r rm -f
find "$RELEASES" -mindepth 1 -maxdepth 1 -type d -printf '%T@ %p\n' | sort -nr | tail -n +4 | cut -d' ' -f2- | while IFS= read -r release; do
  [ "$release" != "$(readlink -f "$CURRENT")" ] || continue
  [ "$release" != "$(readlink -f "$PREVIOUS")" ] || continue
  git -C "$REPOSITORY" worktree remove "$release" 2>/dev/null || true
done
echo "Deployed $SHA successfully."
