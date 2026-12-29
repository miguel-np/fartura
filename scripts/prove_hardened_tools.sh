#!/bin/sh
set -eu
umask 077

ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)"
TOOLS="${1:?Absolute built tool directory is required}"
REPORTS="${2:?Absolute report directory is required}"
case "$TOOLS:$REPORTS" in /*:/*) ;; *) exit 2 ;; esac
case "$(uname -m)" in
  x86_64)
    arch=amd64; suffix=64bit; shell_arch=x86_64
    trivy_sha=c9504e6ff8184b91e8e7266c84ad8538f76347f1e5488e07cb083855883cd9a6
    shell_sha=28827970d4166f58329182a0593f506ea54b40e34f18414ff43392baff9dc754
    ;;
  aarch64)
    arch=arm64; suffix=ARM64; shell_arch=aarch64
    trivy_sha=fd74c0251b136a68532f1cdbe38c3a52c2da1b4f11b0b81f643babfbc36ca595
    shell_sha=ce1d8583a588c1065afc6808ee2d80746d463228323281e625300b3c5df35491
    ;;
  *) exit 2 ;;
esac
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
mkdir -p "$REPORTS" "$WORK/clean/usr/local/bin" "$WORK/positive/usr/local/bin"
PINNED="$ROOT/tools/hardened/approved/$arch.sha256"
python3 "$ROOT/scripts/hardened_toolchain_artifact.py" verify "$TOOLS" "$PINNED" "$arch"
cp "$PINNED" "$REPORTS/tools.sha256"
for tool in actionlint gitleaks docker-compose trivy k6; do
  cp "$TOOLS/$tool" "$WORK/clean/usr/local/bin/$tool"
  go version -m "$TOOLS/$tool" > "$REPORTS/$tool.build.txt"
done

# Checksum-verified vulnerable binary fixture; never execute this archive.
archive="trivy_0.77.0_Linux-$suffix.tar.gz"
curl --fail --silent --show-error --location --retry 3 "https://github.com/aquasecurity/trivy/releases/download/v0.77.0/$archive" -o "$WORK/$archive"
printf '%s  %s\n' "$trivy_sha" "$WORK/$archive" | sha256sum --check
tar -xzf "$WORK/$archive" -C "$WORK" trivy
cp "$WORK/trivy" "$WORK/positive/usr/local/bin/trivy"
"$TOOLS/trivy" image --skip-version-check --disable-telemetry --cache-dir "$WORK/cache" --download-db-only --no-progress
cp "$WORK/cache/db/metadata.json" "$REPORTS/db-metadata.json"
python3 - "$REPORTS/db-metadata.json" <<'PY'
import datetime
import json
import sys
with open(sys.argv[1], encoding="utf-8") as file:
    data = json.load(file)
now = datetime.datetime.now(datetime.timezone.utc)
for key, age in (("UpdatedAt", datetime.timedelta(hours=48)), ("DownloadedAt", datetime.timedelta(minutes=15))):
    stamp = datetime.datetime.fromisoformat(data[key].replace("Z", "+00:00"))
    if not datetime.timedelta(0) <= now - stamp <= age:
        raise SystemExit("Vulnerability database is not fresh.")
print("Fresh vulnerability database:", data["UpdatedAt"])
PY

scan_rootfs() {
  scanner="$1"; subject="$2"; report="$3"; expected_exit="$4"
  status=0
  "$scanner" rootfs --skip-version-check --disable-telemetry --cache-dir "$WORK/cache" \
    --skip-db-update --scanners vuln --ignore-unfixed=false \
    --severity UNKNOWN,LOW,MEDIUM,HIGH,CRITICAL --no-progress --timeout 5m \
    --list-all-pkgs --format json --output "$report" --exit-code 1 "$subject" || status=$?
  test "$status" -eq "$expected_exit"
}
scan_rootfs "$TOOLS/trivy" "$WORK/clean" "$REPORTS/rebuilt-clean.json" 0
python3 "$ROOT/scripts/check_hardened_tools_scan.py" verify "$REPORTS/rebuilt-clean.json" "$TOOLS" "$arch"
python3 "$ROOT/scripts/check_go_osv.py" "$REPORTS/rebuilt-clean.json" "$REPORTS/rebuilt-clean-osv.json" --required
# The independently verified original binary is a positive fixture only.
scan_rootfs "$TOOLS/trivy" "$WORK/positive" "$REPORTS/rebuilt-positive.json" 1
python3 "$ROOT/scripts/check_hardened_tools_scan.py" verify-positive "$REPORTS/rebuilt-positive.json"
# The independent advisory service must also detect a known vulnerable module.
status=0
python3 "$ROOT/scripts/check_go_osv.py" "$REPORTS/rebuilt-positive.json" "$REPORTS/rebuilt-positive-osv.json" --required || status=$?
test "$status" -eq 1
python3 - "$REPORTS/rebuilt-positive-osv.json" <<'PY_OSV'
import json
import sys
with open(sys.argv[1], encoding="utf-8") as file:
    report = json.load(file)
known = {"GO-2026-7037", "GO-2026-7038", "GO-2026-7039", "GO-2026-7049", "GO-2026-7051", "GO-2026-7052"}
if not any(item["module"] == "stdlib" and item["version"] == "v1.27.4" and item["advisory"] in known
           for item in report["findings"]):
    raise SystemExit("Expected OSV positive fixture advisory is missing")
print("OSV positive fixture confirmed.")
PY_OSV

# Real lint and secret-detection behavior. ShellCheck remains independently
# checksum-pinned; its non-Go dependency inventory is not inferred from Trivy.
shell_archive="shellcheck-v0.12.0.linux.$shell_arch.tar.xz"
curl --fail --silent --show-error --location --retry 3 "https://github.com/koalaman/shellcheck/releases/download/v0.12.0/$shell_archive" -o "$WORK/$shell_archive"
printf '%s  %s\n' "$shell_sha" "$WORK/$shell_archive" | sha256sum --check
tar -xJf "$WORK/$shell_archive" -C "$WORK" shellcheck-v0.12.0/shellcheck
(
  cd "$ROOT"
  "$TOOLS/actionlint" -shellcheck "$WORK/shellcheck-v0.12.0/shellcheck"
  "$TOOLS/gitleaks" git --redact --no-banner "$ROOT"
)
mkdir -p "$WORK/fixture"
printf 'clean fixture\n' > "$WORK/fixture/clean"
"$TOOLS/gitleaks" dir --redact --no-banner "$WORK/fixture"
# Generate an intentionally fictional token at runtime; do not commit a token.
printf 'GITHUB_TOKEN=%s%s\n' 'ghp_' 'QWERTYuiopASDFghjklZXCVbnm1234567890' > "$WORK/fixture/finding"
status=0
"$TOOLS/gitleaks" dir --redact --no-banner "$WORK/fixture" || status=$?
test "$status" -eq 1
printf 'name: invalid\non: push\njobs:\n  demo:\n    runs-on: ubuntu-latest\n    steps:\n      - invalid-key: fixture\n' > "$WORK/invalid.yml"
status=0
"$TOOLS/actionlint" "$WORK/invalid.yml" || status=$?
test "$status" -eq 1

# Verify actual k6 JS execution on this native architecture without networking or inherited environment.
mkdir -m 700 "$WORK/k6-home"
cat > "$WORK/k6-smoke.js" <<'JS_K6'
import { check } from 'k6';
export const options = { vus: 1, iterations: 1, thresholds: { checks: ['rate==1'] } };
export default function () {
  check(__ENV.FIXTURE, { 'explicit synthetic variable': value => value === 'synthetic' });
  check(__ENV, { 'no inherited marker': value => value.FARTURA_K6_PRIVATE_MARKER === undefined });
}
JS_K6
env -i HOME="$WORK/k6-home" PATH=/usr/bin:/bin LANG=C.UTF-8 FARTURA_K6_PRIVATE_MARKER=not-for-script \
  "$TOOLS/k6" run --no-usage-report --include-system-env-vars=false -e FIXTURE=synthetic \
  "$WORK/k6-smoke.js" > "$REPORTS/k6-smoke.txt" 2>&1

# Test the rebuilt scanner on actual runtime images, and Compose with those
# exact scanned images in a synthetic local stack, with no build/pull on startup.
(
  cd "$ROOT"
  docker build --pull --tag fartura-hardened-postgres:17.12-r1 docker/hardened/postgres
  docker build --pull --tag fartura-hardened-redis:7.4.12-r1 docker/hardened/redis
)
for pair in postgres:fartura-hardened-postgres:17.12-r1 redis:fartura-hardened-redis:7.4.12-r1; do
  service="${pair%%:*}"; reference="${pair#*:}"
  image_id="$(docker image inspect --format '{{.Id}}' "$reference")"
  printf '%s\n' "$image_id" > "$REPORTS/$service.image-id"
  "$TOOLS/trivy" image --skip-version-check --disable-telemetry --cache-dir "$WORK/cache" \
    --skip-db-update --image-src docker --scanners vuln --ignore-unfixed=false \
    --severity UNKNOWN,LOW,MEDIUM,HIGH,CRITICAL --no-progress --timeout 5m \
    --list-all-pkgs --format json --output "$REPORTS/$service.json" --exit-code 1 "$reference"
  python3 "$ROOT/scripts/check_hardened_image_scan.py" "$REPORTS/$service.json" "$service" "$image_id" "$arch"
  if [ "$service" = postgres ]; then
    python3 "$ROOT/scripts/check_go_osv.py" "$REPORTS/$service.json" "$REPORTS/$service-osv.json" --required
  else
    python3 "$ROOT/scripts/check_go_osv.py" "$REPORTS/$service.json" "$REPORTS/$service-osv.json"
  fi
  test "$(docker image inspect --format '{{.Id}}' "$reference")" = "$image_id"
done
sha256sum "$TOOLS/docker-compose" | cut -d' ' -f1 > "$REPORTS/compose.sha256"
FARTURA_TOOLCHAIN_DIR="$TOOLS" sh "$ROOT/scripts/install_hardened_tools.sh"
FARTURA_TOOLCHAIN_DIR="$TOOLS" COMPOSE_BINARY="$TOOLS/docker-compose" HARDENED_REPORT_DIR="$REPORTS" \
  sh "$ROOT/tests/Ops/hardened-compose.test.sh"
python3 "$ROOT/scripts/hardened_toolchain_artifact.py" verify "$TOOLS" "$PINNED" "$arch"
echo HARDENED_CI_TOOLCHAIN_NATIVE_OK
