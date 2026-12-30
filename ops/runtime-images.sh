#!/bin/sh
# Shared runtime image policy. Callers must never pull or start an unverified image.
# shellcheck shell=sh

RUNTIME_CADDY='fartura-hardened-caddy:2.11.9-r2'
RUNTIME_POSTGRES='fartura-hardened-postgres:17.12-r1'
RUNTIME_REDIS='fartura-hardened-redis:7.4.12-r1'
RUNTIME_AWS='amazon/aws-cli:2.44.9@sha256:3bf049eeb7a834034d466c5b3ccd7e7bd77a59ccbb6b47d1ddae058296bd01f1'

runtime_image_id() {
  result="$(docker image inspect --format '{{.Id}}' "$1")" || return 1
  case "$result" in
    sha256:*) ;;
    *) echo 'Invalid local Docker image identity.' >&2; return 1 ;;
  esac
  case "${result#sha256:}" in
    *[!0-9a-f]*|'') return 1 ;;
  esac
  [ "${#result}" -eq 71 ] || return 1
  printf '%s\n' "$result"
}

runtime_scan() {
  # The scanner is bound to the policy, not caller-provided image overrides.
  APP_IMAGE="${FARTURA_IMAGE:-fartura:local}" \
    FARTURA_TOOLCHAIN_HOME="${FARTURA_TOOLCHAIN_HOME:-${FARTURA_ROOT:-/opt/fartura}/toolchains}" \
    sh "$RUNTIME_ROOT/scripts/scan_hardened_images.sh" "$@"
}

runtime_compose() {
  FARTURA_TOOLCHAIN_HOME="${FARTURA_TOOLCHAIN_HOME:-${FARTURA_ROOT:-/opt/fartura}/toolchains}" \
    sh "$RUNTIME_ROOT/scripts/run_hardened_tool.sh" docker-compose --project-name "$PROJECT" --project-directory "$RELEASE" -f "$RELEASE/compose.prod.yaml" "$@"
}

runtime_verify_compose() {
  # Inspect effective image references (including the backup-only profile) without printing configuration or secrets.
  config_file="$(mktemp)" || return 1
  if ! runtime_compose --profile backup config --format json > "$config_file"; then
    rm -f "$config_file"
    return 1
  fi
  if ! python3 "$RUNTIME_ROOT/scripts/check_runtime_images.py" "$config_file" "${FARTURA_IMAGE:-fartura:local}" \
    "$RUNTIME_CADDY" "$RUNTIME_POSTGRES" "$RUNTIME_REDIS" "$RUNTIME_AWS"; then
    rm -f "$config_file"
    return 1
  fi
  rm -f "$config_file"
}

runtime_verify_running() {
  service="$1"
  expected="$(runtime_image_id "$2")" || return 1
  container="$(runtime_compose ps --status running -q "$service")" || return 1
  [ -n "$container" ] || { echo "Required service is not running: $service" >&2; return 1; }
  actual="$(docker inspect --format '{{.Image}}' "$container")" || return 1
  [ "$actual" = "$expected" ] || { echo "Service image does not match the verified local image: $service" >&2; return 1; }
}

runtime_verify_scan_identity() {
  # Verify that the exact scan subject still corresponds to the local image.
  arch="$(uname -m)"
  case "$arch" in x86_64) arch=amd64 ;; aarch64) arch=arm64 ;; *) return 1 ;; esac
  reports="${HARDENED_REPORT_DIR:-var/ci/hardened-images/$arch}"
  for service in "$@"; do
    case "$service" in
      app) reference="${FARTURA_IMAGE:-fartura:local}" ;;
      caddy) reference="$RUNTIME_CADDY" ;;
      postgres) reference="$RUNTIME_POSTGRES" ;;
      redis) reference="$RUNTIME_REDIS" ;;
      aws) reference="$RUNTIME_AWS" ;;
      *) return 1 ;;
    esac
    expected="$(cat "$reports/$service.image-id")" || return 1
    [ "$(runtime_image_id "$reference")" = "$expected" ] || {
      echo "Image changed after vulnerability scan: $service" >&2; return 1;
    }
  done
}
