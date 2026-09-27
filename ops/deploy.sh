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

[ -n "$SHA" ] || { echo "Usage: $0 <40-char-main-commit-sha>" >&2; exit 2; }
[ -f "$ROOT/.env" ] || { echo "Missing $ROOT/.env" >&2; exit 1; }
[ -d "$REPOSITORY/.git" ] || { echo "Missing repository clone at $REPOSITORY" >&2; exit 1; }

case "$SHA" in
  ???????*) : ;;
  *) echo "Invalid commit SHA." >&2; exit 2 ;;
esac
case "$SHA" in
  *[!0-9a-f]*) echo "Invalid commit SHA." >&2; exit 2 ;;
esac
[ "$(printf "%s" "$SHA" | wc -c)" -eq 40 ] || { echo "Invalid commit SHA length." >&2; exit 2; }

mkdir -p "$RELEASES" "$BACKUPS"
git -C "$REPOSITORY" fetch --prune origin main
git -C "$REPOSITORY" cat-file -e "$SHA^{commit}"

if [ -d "$RELEASES/$SHA" ]; then
  git -C "$REPOSITORY" worktree remove --force "$RELEASES/$SHA" 2>/dev/null || true
fi
git -C "$REPOSITORY" worktree add --detach "$RELEASES/$SHA" "$SHA"
ln -sfn "$ROOT/.env" "$RELEASES/$SHA/.env"

if [ -L "$CURRENT" ]; then
  ln -sfn "$(readlink "$CURRENT")" "$PREVIOUS"
fi
ln -sfn "$RELEASES/$SHA" "$CURRENT"

rollback_on_error() {
  status=$?
  if [ "$status" -ne 0 ] && [ -L "$PREVIOUS" ]; then
    ln -sfn "$(readlink "$PREVIOUS")" "$CURRENT"
    docker compose --project-name "$PROJECT" --project-directory "$CURRENT" -f "$CURRENT/compose.prod.yaml" up -d --build
  fi
  exit "$status"
}
trap rollback_on_error EXIT INT TERM

cd "$CURRENT"
docker compose --project-name "$PROJECT" -f compose.prod.yaml build --pull
docker compose --project-name "$PROJECT" -f compose.prod.yaml up -d database redis

timestamp="$(date -u +%Y%m%dT%H%M%SZ)"
docker compose --project-name "$PROJECT" -f compose.prod.yaml exec -T database sh -c 'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" --format=custom --no-owner --no-acl' > "$BACKUPS/pre-$SHA-$timestamp.dump"
docker compose --project-name "$PROJECT" -f compose.prod.yaml run --rm app php bin/console doctrine:migrations:migrate --no-interaction
docker compose --project-name "$PROJECT" -f compose.prod.yaml up -d app worker web

domain="$(sed -n "s/^FARTURA_DOMAIN=//p" "$CURRENT/.env")"
[ -n "$domain" ] || { echo "FARTURA_DOMAIN must be configured in $ROOT/.env." >&2; exit 1; }

curl --fail --silent --show-error --retry 20 --retry-delay 2 "https://$domain/health/ready" >/dev/null
curl --fail --silent --show-error --retry 5 --retry-delay 2 "https://$domain/" >/dev/null

find "$BACKUPS" -type f -name "pre-*.dump" -printf "%T@ %p\n" | sort -nr | tail -n +8 | cut -d" " -f2- | xargs -r rm -f
find "$RELEASES" -mindepth 1 -maxdepth 1 -type d -printf "%T@ %p\n" | sort -nr | tail -n +4 | cut -d" " -f2- | while IFS= read -r release; do git -C "$REPOSITORY" worktree remove --force "$release" 2>/dev/null || true; done

trap - EXIT INT TERM
echo "Deployed $SHA successfully."