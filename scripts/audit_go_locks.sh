#!/bin/sh
set -eu
umask 077
ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)"
OUTPUT="${1:?Absolute inventory output directory required}"
case "$OUTPUT" in /*) ;; *) exit 2 ;; esac
mkdir -p "$OUTPUT"
[ -z "$(ls -A "$OUTPUT")" ] || { echo 'Inventory output directory must be empty.' >&2; exit 2; }
WORK="$(mktemp -d)"
cleanup() {
  status=$?
  cleanup_status=0
  if [ -d "$WORK/gopath/pkg/mod" ]; then
    find "$WORK/gopath/pkg/mod" -type d -exec chmod u+w {} + || cleanup_status=$?
  fi
  rm -rf "$WORK" || cleanup_status=$?
  [ "$status" -eq 0 ] || exit "$status"
  exit "$cleanup_status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
mkdir -p "$WORK/home" "$WORK/tmp"
export HOME="$WORK/home" GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null GIT_TERMINAL_PROMPT=0
export GOTOOLCHAIN=local GOENV=off GOWORK=off GOFLAGS='' GOPROXY=https://proxy.golang.org GOSUMDB=sum.golang.org
export GOPRIVATE='' GONOSUMDB='' GONOPROXY=none GOINSECURE='' GOVCS='*:off'
export GOPATH="$WORK/gopath" GOMODCACHE="$WORK/gopath/pkg/mod" GOCACHE="$WORK/cache" GOTMPDIR="$WORK/tmp"
test "$(go version)" = 'go version go1.27.5 linux/amd64'
go telemetry off
for source in docker/hardened/caddy docker/hardened/postgres tools/hardened/actionlint tools/hardened/compose tools/hardened/gitleaks tools/hardened/trivy tools/hardened/k6; do
  name="${source##*/}"
  module="$WORK/$name"
  mkdir "$module"
  cp "$ROOT/$source/go.mod" "$ROOT/$source/go.sum" "$module/"
  (
    cd "$module"
    sha256sum go.mod go.sum > "$WORK/$name.sha256"
    # Resolve public module metadata, never build or tidy a source-free snapshot.
    go list -mod=readonly -m -u -json all > "$OUTPUT/$name.json"
    sha256sum --check "$WORK/$name.sha256"
  )
done
python3 "$ROOT/scripts/summarize_go_updates.py" "$OUTPUT"
