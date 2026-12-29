#!/usr/bin/env bash
set -euo pipefail

# The production CI job owns this disposable Compose project.
test "${GITHUB_ACTIONS:-}" = true
test "${COMPOSE_PROJECT_NAME:-}" = fartura-ci
test "${COMPOSE_FILE:-}" = compose.prod.yaml:compose.ci.yaml
compose=("$FARTURA_TOOLCHAIN_DIR/docker-compose")
output="$RUNNER_TEMP/production-load"
mkdir -p "$output"
printf '%s\n' "$GITHUB_SHA" >"$output/commit.txt"

"${compose[@]}" exec -T database psql -X -v ON_ERROR_STOP=1 -U fartura -d fartura < tests/load/production-fixture.sql >/dev/null
endpoint=$("${compose[@]}" port web 80)
[[ "$endpoint" =~ ^127\.0\.0\.1:[0-9]+$ ]]
base_url="http://localhost:${endpoint##*:}"
containers=()
for service in app web worker database redis; do
    container=$("${compose[@]}" ps --status running -q "$service")
    test -n "$container"
    containers+=("$container")
done

sample_stack() {
    date -u '+%FT%TZ'
    curl --noproxy '*' --fail --silent --show-error --max-time 5 \
        --header "Authorization: Bearer $FARTURA_METRICS_TOKEN" "$base_url/metrics"
    "${compose[@]}" exec -T database psql -X -At -U fartura -d fartura -c \
        "SELECT 'pg_connections|' || count(*) FILTER (WHERE backend_type = 'client backend') || '|' || current_setting('max_connections') FROM pg_stat_activity"
    "${compose[@]}" exec -T redis sh -c 'REDISCLI_AUTH="$REDIS_PASSWORD" redis-cli INFO memory' \
        | tr -d '\r' | awk -F: '$1 == "used_memory" || $1 == "maxmemory"'
    docker stats --no-stream --format '{{.Name}} {{.CPUPerc}} {{.MemUsage}}' "${containers[@]}"
}

sample_stack >>"$output/resources.txt"
(
    while sleep 15; do
        sample_stack >>"$output/resources.txt" 2>>"$output/sampling-errors.txt" || true
    done
) &
sampler_pid=$!
trap 'kill "$sampler_pid" 2>/dev/null || true' EXIT

hold_seconds=60
if [[ "${GITHUB_EVENT_NAME:-}" == schedule || "${GITHUB_EVENT_NAME:-}" == workflow_dispatch ]]; then
    hold_seconds=300
fi
# The exact native binary is part of the verified CI toolchain artifact.
# Give the load process no runner credentials, proxy variables, or persistent config.
k6="$(sh scripts/resolve_hardened_tool.sh k6)"
mkdir -m 700 "$output/k6-home"
env -i HOME="$output/k6-home" PATH=/usr/bin:/bin LANG=C.UTF-8 \
    "$k6" run --no-usage-report --include-system-env-vars=false \
    -e "BASE_URL=$base_url" -e LOAD_TARGET_ENV=local \
    -e LOAD_TEST_RECIPE_PATH=/es/recetas/carga-ci-1 \
    -e LOAD_VUS=2 -e LOAD_THINK_SECONDS=6 -e "LOAD_HOLD_SECONDS=$hold_seconds" \
    --summary-export="$output/k6-summary.json" "$PWD/tests/load/public.js"

kill "$sampler_pid"
wait "$sampler_pid" 2>/dev/null || true
sample_stack >>"$output/resources.txt"

# Exercise recovery after the baseline on the same isolated stack.
if [[ "${GITHUB_EVENT_NAME:-}" == schedule || "${GITHUB_EVENT_NAME:-}" == workflow_dispatch ]]; then
    for service in redis database worker; do
        started=$SECONDS
        "${compose[@]}" restart "$service"
        curl --noproxy '*' --fail --silent --show-error --retry 15 --retry-all-errors --retry-delay 1 \
            --max-time 5 "$base_url/health/ready" >/dev/null
        if ! "${compose[@]}" exec -T app php bin/console runtime:probe "$(openssl rand -hex 12)"; then
            "${compose[@]}" logs --no-color --tail 60 worker "$service"
            exit 1
        fi
        printf '%s %s recovered in %ss\n' "$(date -u '+%FT%TZ')" "$service" "$((SECONDS - started))" | tee -a "$output/recovery.txt"
    done
fi
