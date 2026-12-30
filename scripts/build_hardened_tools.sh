#!/bin/sh
set -eu
umask 077

ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)"
OUTPUT="${1:?Absolute output directory is required}"
case "$OUTPUT" in /*) ;; *) echo 'Use an absolute output directory.' >&2; exit 2 ;; esac
mkdir -p "$OUTPUT"
test -z "$(ls -A "$OUTPUT")" || { echo 'Output directory must be empty.' >&2; exit 2; }
case "$(uname -m)" in
  x86_64) arch=amd64; go_sha=174b28eaedab04ef98bf14ee72d24122d14f66fcde618c76028b61d9f88fff91 ;;
  aarch64) arch=arm64; go_sha=6646f0fca41f88090aef3ebbfc2b93a80b33c329f16f8a140302809eea0ebbdb ;;
  *) echo 'Unsupported native toolchain architecture.' >&2; exit 2 ;;
esac
WORK="$(mktemp -d)"
cleanup() {
  status=$?
  cleanup_status=0
  # Go makes downloaded module directories read-only. Re-enable write
  # permission only on directories in this build's private module cache;
  # find does not follow symlinks and no host Go cache is touched.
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
mkdir -p "$WORK/bin" "$WORK/tmp" "$WORK/home"
archive="go1.27.5.linux-$arch.tar.gz"
curl --disable --fail --silent --show-error --location --retry 3 "https://go.dev/dl/$archive" -o "$WORK/$archive"
printf '%s  %s\n' "$go_sha" "$WORK/$archive" | sha256sum --check
tar -xzf "$WORK/$archive" -C "$WORK"
export PATH="$WORK/go/bin:$PATH"
# Keep the build isolated from user-level Git/Go configuration and credentials.
export HOME="$WORK/home" GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null GIT_TERMINAL_PROMPT=0
export GOTOOLCHAIN=local CGO_ENABLED=0 GOENV=off GOWORK=off GOFLAGS=''
export GOOS=linux GOARCH="$arch"
export GOPROXY=https://proxy.golang.org GOSUMDB=sum.golang.org GOPRIVATE='' GONOSUMDB='' GONOPROXY=none GOINSECURE=''
export GOPATH="$WORK/gopath" GOMODCACHE="$WORK/gopath/pkg/mod" GOCACHE="$WORK/cache" GOTMPDIR="$WORK/tmp" TMPDIR="$WORK/tmp"
# Telemetry setting is written only to this private HOME.
go telemetry off
test "$(go version)" = "go version go1.27.5 linux/$arch"
go version

build() {
  tool="$1"; repository="$2"; tag="$3"; revision="$4"; mod_sha="$5"; sum_sha="$6"; shift 6
  source="$WORK/$tool"
  printf '\nBuilding %s from %s (%s)\n' "$tool" "$tag" "$revision"
  git -c core.hooksPath=/dev/null clone --quiet --depth 1 --branch "$tag" "$repository" "$source"
  test "$(git -C "$source" rev-parse HEAD)" = "$revision"
  cp "$ROOT/tools/hardened/$tool/go.mod" "$ROOT/tools/hardened/$tool/go.sum" "$source/"
  (
    cd "$source"
    printf '%s  %s\n' "$mod_sha" go.mod "$sum_sha" go.sum > "$WORK/$tool.lock.sha256"
    sha256sum --check "$WORK/$tool.lock.sha256"
    go build -p 3 -mod=readonly -trimpath -o "$WORK/bin/$tool" "$@"
    go mod verify
    sha256sum --check "$WORK/$tool.lock.sha256"
    go version -m "$WORK/bin/$tool" > "$WORK/$tool.build.txt"
    grep -F "vcs.revision=$revision" "$WORK/$tool.build.txt"
    install -m 0755 "$WORK/bin/$tool" "$OUTPUT/$tool"
    cp "$WORK/$tool.build.txt" "$OUTPUT/$tool.build.txt"
  )
}

build actionlint https://github.com/rhysd/actionlint.git v1.7.12 914e7df21a07ef503a81201c76d2b11c789d3fca \
  0dc7bfb18109a85d88dffae47f795d9f43703df98766210292e5c89469ac3035 ea0505500c2788b7a98c03f33cf9bf70f758f399f0c539afb669ea956033fc76 \
  ./cmd/actionlint
build gitleaks https://github.com/gitleaks/gitleaks.git v8.30.1 83d9cd684c87d95d656c1458ef04895a7f1cbd8e \
  085f78a6d4ff190802bf436fd81477eb367b0affdd83c4ea1cc15fb2d3812050 4ca05f56dd11831ad29cb3ddb8c79a0fab1fef8bbd1b848e2ab9404a236f44e8 \
  -ldflags '-X=github.com/zricethezav/gitleaks/v8/version.Version=8.30.1-fartura.1' .
build compose https://github.com/docker/compose.git v5.8.1 60046ef6022f64924562cb01806aaee0353ea5a1 \
  c9818430a966f82f0f4a0c468dadedb5e25fb38183ecadf9487ad0dd26a64bbe f0d0fc28756427046d61e6d0954c7ca31e8dae5ec8c84bba5075eea61b6bb21b \
  -tags e2e -ldflags '-w -X github.com/docker/compose/v5/internal.Version=v5.8.1-fartura.1' ./cmd
build trivy https://github.com/aquasecurity/trivy.git v0.77.0 4443afacf0ed5869ea54462418ba06d9aaecdc0d \
  3df63fa8c4bb8f7796a71527039c556422054ab718f9aa3e7ef948ee1e733e72 ccc2ecad26d97218bd10bdbe9d9b0b0d83ef5154d0bb8cbabcd3120f6da21048 \
  -ldflags '-s -w -X github.com/aquasecurity/trivy/pkg/version/app.ver=0.77.0' ./cmd/trivy
build k6 https://github.com/grafana/k6.git v2.4.0 dd9395906d48437a8d7ab53e309afa47ad8d67e0 \
  eee133310e618946a19ee65621110f38235a6cae15598126eb26b30c1dec36ab 7696130d17f69dc1d0d7f6bda1f6eb1e6cea4cc20788a6dc30dd9d48b7764e94 \
  -ldflags '-s -w' .
# Compose's conventional standalone filename is required for its CLI mode.
mv "$OUTPUT/compose" "$OUTPUT/docker-compose"
(
  cd "$OUTPUT"
  sha256sum actionlint gitleaks docker-compose trivy k6 > SHA256SUMS
)
