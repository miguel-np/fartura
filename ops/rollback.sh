#!/bin/sh
set -eu

ROOT="${FARTURA_ROOT:-/opt/fartura}"
CURRENT="$ROOT/current"
PREVIOUS="$ROOT/previous"
PROJECT="fartura"

[ -L "$PREVIOUS" ] || { echo "No previous release is available." >&2; exit 1; }
target="$(readlink "$PREVIOUS")"
ln -sfn "$target" "$CURRENT"
docker compose --project-name "$PROJECT" --project-directory "$CURRENT" -f "$CURRENT/compose.prod.yaml" up -d --build
domain="$(sed -n "s/^FARTURA_DOMAIN=//p" "$CURRENT/.env")"
curl --fail --silent --show-error --retry 20 --retry-delay 2 "https://$domain/health/ready" >/dev/null
echo "Rolled back application to $(basename "$target"). Database schema was not rolled back."