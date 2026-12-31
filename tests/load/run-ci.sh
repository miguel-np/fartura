#!/usr/bin/env bash
set -euo pipefail

# The production CI job owns this disposable Compose project.
test "${GITHUB_ACTIONS:-}" = true
test "${COMPOSE_PROJECT_NAME:-}" = fartura-ci
test "${COMPOSE_FILE:-}" = compose.prod.yaml:compose.ci.yaml
compose=("$FARTURA_TOOLCHAIN_DIR/docker-compose")
output="$RUNNER_TEMP/production-load"
fixture=$(mktemp -d "$RUNNER_TEMP/load-fixture.XXXXXX")
sampler_pid=

stop_sampler() {
    if [[ -n "$sampler_pid" ]]; then
        kill "$sampler_pid" 2>/dev/null || true
        wait "$sampler_pid" 2>/dev/null || true
        sampler_pid=
    fi
}

trap 'stop_sampler; rm -rf "$fixture"' EXIT

mkdir -p "$output" "$fixture/k6-home"
printf '%s\n' "$GITHUB_SHA" >"$output/commit.txt"
{
    printf 'runner_cpu_count=%s\n' "$(nproc)"
    awk '/^MemTotal:/ { print "runner_memory_kib=" $2 }' /proc/meminfo
} >"$output/runner.txt"

endpoint=$("${compose[@]}" port web 443)
[[ "$endpoint" =~ ^127\.0\.0\.1:[0-9]+$ ]]
base_url="https://localhost:${endpoint##*:}"
"${compose[@]}" exec -T web cat /data/caddy/pki/authorities/local/root.crt >"$fixture/ca.pem"
curl_https=(curl --noproxy '*' --cacert "$fixture/ca.pem" --fail --silent --show-error --max-time 5)

psql_ci() {
    "${compose[@]}" exec -T database psql -X -At -v ON_ERROR_STOP=1 -U fartura -d fartura "$@"
}

seed_catalog() {
    psql_ci -v "first_recipe=$1" -v "last_recipe=$2" < tests/load/production-fixture.sql >/dev/null
}

# Random credentials and the fixture image stay out of the artifacts.
password=$(openssl rand -hex 24)
password_hash=$(printf '%s' "$password" | "${compose[@]}" exec -T app php -r \
    'require "vendor/autoload.php";
    echo (new Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher())->hash(stream_get_contents(STDIN));')
psql_ci -v "password_hash=$password_hash" < tests/load/production-accounts.sql >/dev/null

# Create the in-memory bucket on the isolated service, then generate a synthetic JPEG.
# shellcheck disable=SC2016
"${compose[@]}" exec -T app php -r '
    $context = stream_context_create(["http" => ["method" => "PUT", "timeout" => 2]]);
    for ($i = 0; $i < 10; ++$i) {
        if (false !== @file_get_contents("http://load-storage:5000/fartura-ci-media", false, $context)) {
            exit(0);
        }
        sleep(1);
    }
    fwrite(STDERR, "Cannot create the disposable load bucket.\n");
    exit(1);
'
# shellcheck disable=SC2016
"${compose[@]}" exec -T app php -r '
    $image = imagecreatetruecolor(1600, 1000);
    for ($y = 0; $y < 1000; $y += 8) {
        for ($x = 0; $x < 1600; $x += 8) {
            imagefilledrectangle($image, $x, $y, $x + 7, $y + 7, (($x * 113) ^ ($y * 277)) & 0xFFFFFF);
        }
    }
    imagejpeg($image, null, 86);
' >"$fixture/carga.jpg"

profile=smoke
if [[ "${GITHUB_EVENT_NAME:-}" == schedule || "${GITHUB_EVENT_NAME:-}" == workflow_dispatch ]]; then
    profile=extended
fi
k6=$(sh scripts/resolve_hardened_tool.sh k6)

run_k6() {
    # Keep only the explicit parameters and the local CA in the native generator.
    env -i HOME="$fixture/k6-home" PATH=/usr/bin:/bin LANG=C.UTF-8 SSL_CERT_FILE="$fixture/ca.pem" \
        "$k6" run --no-usage-report --include-system-env-vars=false \
        -e "BASE_URL=$base_url" -e LOAD_TARGET_ENV=ci-disposable -e "LOAD_PROFILE=$profile" \
        -e "LOAD_MODE=$1" -e "LOAD_CATALOG_SIZE=$2" -e "LOAD_TEST_PASSWORD=$password" \
        -e "LOAD_IMAGE=$fixture/carga.jpg" \
        --summary-export="$output/$3-k6.json" "$PWD/tests/load/capacity.js"
}

sample_stack() {
    local phase=$1 collected prometheus postgres redis stats
    collected=$(date -u '+%FT%TZ')
    prometheus=$("${curl_https[@]}" --header "Authorization: Bearer $FARTURA_METRICS_TOKEN" "$base_url/metrics") || return
    postgres=$(psql_ci -c "SELECT 'pg_connections|' || count(*) FILTER (WHERE backend_type = 'client backend') || '|' ||
        count(*) FILTER (WHERE backend_type = 'client backend' AND state = 'active') || '|' ||
        current_setting('max_connections') FROM pg_stat_activity") || return
    redis=$("${compose[@]}" exec -T redis redis-cli INFO all) || return
    stats=$(docker stats --no-stream --format 'docker|{{.Name}}|{{.CPUPerc}}|{{.MemUsage}}' "${containers[@]}") || return
    printf 'sample|%s|%s\n%s\n%s\n%s\n' "$collected" "$phase" "$postgres" "$stats" "$prometheus"
    tr -d '\r' <<<"$redis" | awk -F: '$1 ~ /^(used_memory|maxmemory|evicted_keys|connected_clients|blocked_clients|keyspace_hits|keyspace_misses)$/ { print "redis|" $1 "|" $2 }'
}

queue_state() {
    psql_ci -F '|' -c "SELECT count(*) FILTER (WHERE queue_name = 'async'),
        count(*) FILTER (WHERE queue_name = 'failed') FROM messenger_messages"
}

verify_worker() {
    local phase=$1 previous_upload=$2 expected=$3
    local state total ready unready
    for _ in {1..30}; do
        state=$(queue_state)
        if [[ "$state" == '0|0' ]]; then
            break
        fi
        sleep 1
    done
    # The HTTP 202 can succeed even when dispatch fails. Require the actual
    # uploads from this phase to be ready and each variant to exist in the DB.
    IFS='|' read -r total ready unready < <(psql_ci -F '|' -v "previous_upload=$previous_upload" <<'SQL'
SELECT count(*),
       count(*) FILTER (WHERE status = 'ready' AND variants::jsonb ?& ARRAY['thumb','medium','large']),
       count(*) FILTER (WHERE status <> 'ready')
FROM media_asset
WHERE id > :'previous_upload'::uuid;
SQL
)
    printf 'worker|%s|uploads=%s|ready=%s|unready=%s|queues=%s\n' \
        "$phase" "$total" "$ready" "$unready" "$state" | tee -a "$output/worker.txt"
    [[ "$state" == '0|0' && "$total" -ge "$expected" && "$total" -eq "$ready" ]] || return 1
    psql_ci -F '|' -v "previous_upload=$previous_upload" <<'SQL' | tee -a "$output/worker.txt"
SELECT 'ready_latency_seconds', count(*),
       round(percentile_cont(0.50) WITHIN GROUP (ORDER BY elapsed)::numeric, 3),
       round(percentile_cont(0.95) WITHIN GROUP (ORDER BY elapsed)::numeric, 3),
       round(percentile_cont(0.99) WITHIN GROUP (ORDER BY elapsed)::numeric, 3)
FROM (
    SELECT extract(epoch FROM updated_at - created_at) AS elapsed
    FROM media_asset WHERE status = 'ready' AND id > :'previous_upload'::uuid
) AS timings;
SQL
}

latest_upload() {
    psql_ci -c "SELECT coalesce((SELECT id::text FROM media_asset ORDER BY id DESC LIMIT 1), '00000000-0000-0000-0000-000000000000')"
}

resource_peaks() {
    awk -F '|' -v phase="$1" '
        $1 == "sample" { selected = ($3 == phase); samples += selected }
        selected && $1 == "pg_connections" {
            if ($2 > clients) clients = $2
            if ($3 > active) active = $3
            pg_limit = $4
        }
        selected && $1 == "redis" && $2 == "used_memory" && $3 > memory { memory = $3 }
        selected && /^fartura_messenger_async_messages / {
            split($0, metric, " ")
            if (metric[2] > backlog) backlog = metric[2]
        }
        END {
            printf "resources|%s|samples=%d|pg_clients=%d/%d|pg_active=%d|redis_peak_bytes=%d|async_peak=%d\n",
                phase, samples, clients, pg_limit, active, memory, backlog
            if (samples < 5) exit 1
        }
    ' "$output/resources.txt"
}

measure_catalog() {
    local size=$1 phase="catalog-$1" previous_upload phase_status=0
    previous_upload=$(latest_upload)
    sample_stack "$phase" >>"$output/resources.txt"
    (
        while sleep 5; do
            sample_stack "$phase" >>"$output/resources.txt" 2>>"$output/sampling-errors.txt" ||
                printf '%s|%s|sample failed\n' "$(date -u '+%FT%TZ')" "$phase" >>"$output/sampling-errors.txt"
        done
    ) &
    sampler_pid=$!
    run_k6 measure "$size" "$phase" || phase_status=$?
    stop_sampler
    sample_stack "$phase" >>"$output/resources.txt"
    # A before/after pair alone cannot establish what happened under load.
    resource_peaks "$phase"
    verify_worker "$phase" "$previous_upload" 2
    if (( phase_status != 0 )); then
        load_status=$phase_status
    fi
}

load_status=0
containers=()
for service in app web worker database redis load-storage; do
    container=$("${compose[@]}" ps --status running -q "$service")
    test -n "$container"
    containers+=("$container")
done

if [[ "$profile" == extended ]]; then
    seed_catalog 1 1000
    run_k6 prepare 1000 bootstrap
    measure_catalog 1000
    seed_catalog 1001 10000
else
    seed_catalog 1 10000
    run_k6 prepare 10000 bootstrap
fi
measure_catalog 10000

if [[ "$profile" == extended ]]; then
    for service in redis database; do
        started=$SECONDS
        "${compose[@]}" restart "$service"
        "${curl_https[@]}" --retry 15 --retry-all-errors --retry-delay 1 "$base_url/health/ready" >/dev/null
        "${compose[@]}" exec -T app php bin/console runtime:probe "$(openssl rand -hex 12)"
        printf '%s %s recovered in %ss\n' "$(date -u '+%FT%TZ')" "$service" "$((SECONDS - started))" | tee -a "$output/recovery.txt"
    done

    started=$SECONDS
    previous_upload=$(latest_upload)
    "${compose[@]}" stop worker
    run_k6 backlog 10000 worker-recovery
    queued=$(queue_state)
    printf 'worker-stopped|%s\n' "$queued" >>"$output/worker.txt"
    test "$queued" = '3|0'
    "${compose[@]}" start worker
    verify_worker recovery "$previous_upload" 3
    "${compose[@]}" exec -T app php bin/console runtime:probe "$(openssl rand -hex 12)"
    printf '%s worker processed 3 queued uploads and the runtime probe in %ss\n' \
        "$(date -u '+%FT%TZ')" "$((SECONDS - started))" | tee -a "$output/recovery.txt"
fi
exit "$load_status"
