#!/bin/sh
set -eu
umask 077

CADDY_IMAGE="${CADDY_IMAGE:-fartura-hardened-caddy:2.11.9-r1}"
POSTGRES_IMAGE="${POSTGRES_IMAGE:-fartura-hardened-postgres:17.12-r1}"
REDIS_IMAGE="${REDIS_IMAGE:-fartura-hardened-redis:7.4.12-r1}"
AWS_IMAGE="${AWS_IMAGE:-amazon/aws-cli:2.44.9@sha256:3bf049eeb7a834034d466c5b3ccd7e7bd77a59ccbb6b47d1ddae058296bd01f1}"
ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/../.." && pwd)"
TMP="$(mktemp -d)"
PREFIX="fartura-proof-$$"
PG_SOURCE="$PREFIX-pg-source"
PG_RESTORE="$PREFIX-pg-restore"
REDIS="$PREFIX-redis"
UPSTREAM="$PREFIX-upstream"
PROXY="$PREFIX-proxy"
NETWORK="$PREFIX-net"

cleanup() {
  docker rm -fv "$PG_SOURCE" "$PG_RESTORE" "$REDIS" "$UPSTREAM" "$PROXY" >/dev/null 2>&1 || true
  docker network rm "$NETWORK" >/dev/null 2>&1 || true
  rm -rf "$TMP"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

wait_pg() {
  container="$1"
  for attempt in $(seq 1 60); do
    if docker logs "$container" 2>&1 | grep -q 'PostgreSQL init process complete; ready for start up.' &&
       docker exec "$container" pg_isready -U postgres -d postgres >/dev/null 2>&1; then
      return 0
    fi
    sleep 1
  done
  echo "Isolated PostgreSQL did not become ready: $container" >&2
  docker logs "$container" >&2
  return 1
}

# PostgreSQL: keep the original privilege boundary and round-trip actual data.
docker run --rm --pull never --network none "$POSTGRES_IMAGE" sh -ec '
  test "$(id -u)" = 0
  test "$(gosu postgres id -u)" = "$(id -u postgres)"
  test "$(gosu postgres id -g)" = "$(id -g postgres)"
  test "$(gosu postgres id -u)" != 0
  test "$PGDATA" = /var/lib/postgresql/data
  postgres --version
'
for container in "$PG_SOURCE" "$PG_RESTORE"; do
  docker run -d --pull never --name "$container" --network none \
    -e POSTGRES_PASSWORD=fixture-only-password "$POSTGRES_IMAGE" >/dev/null
  wait_pg "$container"
done
docker exec "$PG_SOURCE" psql -U postgres -d postgres -v ON_ERROR_STOP=1 \
  -c "CREATE TABLE proof (id integer PRIMARY KEY, label text NOT NULL); INSERT INTO proof VALUES (1,'fartura'),(2,'restore');" >/dev/null
docker exec "$PG_SOURCE" pg_dump -U postgres -d postgres --format=custom --no-owner --no-acl > "$TMP/proof.dump"
test -s "$TMP/proof.dump"
docker exec "$PG_RESTORE" createdb -U postgres proof
docker exec -i "$PG_RESTORE" pg_restore -U postgres --dbname=proof --exit-on-error --no-owner --no-acl < "$TMP/proof.dump"
test "$(docker exec "$PG_RESTORE" psql -U postgres -d proof -Atqc "SELECT string_agg(label, ',' ORDER BY id) FROM proof")" = 'fartura,restore'
echo 'HARDENED_POSTGRES_PRIVILEGE_AND_RESTORE_OK'

# Redis: authenticate, write and prove append-only data survives a restart.
docker run -d --pull never --name "$REDIS" --network none \
  -e REDISCLI_AUTH=fixture-only-password "$REDIS_IMAGE" \
  redis-server --appendonly yes --requirepass fixture-only-password >/dev/null
wait_redis() {
  for attempt in $(seq 1 30); do
    if docker exec "$REDIS" redis-cli --no-auth-warning ping 2>/dev/null | grep -q '^PONG$'; then
      return 0
    fi
    sleep 1
  done
  docker logs "$REDIS" >&2
  return 1
}
wait_redis
test "$(docker exec "$REDIS" redis-cli --no-auth-warning SET fartura:proof persisted)" = OK
docker restart "$REDIS" >/dev/null
wait_redis
test "$(docker exec "$REDIS" redis-cli --no-auth-warning GET fartura:proof)" = persisted
echo 'HARDENED_REDIS_AUTH_AND_PERSISTENCE_OK'

# Caddy: use real project config validation, then a loopback-only TLS proxy.
docker run --rm --pull never --network none -e FARTURA_DOMAIN=localhost \
  -v "$ROOT/Caddyfile:/etc/caddy/Caddyfile:ro" "$CADDY_IMAGE" \
  caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile
docker run --rm --pull never --network none \
  -v "$ROOT/tests/E2E/Caddyfile.performance:/etc/caddy/Caddyfile:ro" "$CADDY_IMAGE" \
  caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile
mkdir -p "$TMP/site"
python3 - "$TMP/site/index.html" <<'PY'
import sys
with open(sys.argv[1], 'w', encoding='utf-8') as output:
    output.write('<html><body>' + 'Fartura isolated proxy proof. ' * 2000 + '</body></html>')
PY
cat > "$TMP/upstream.caddy" <<'CONFIG'
{
  admin off
  auto_https off
}
:8080 {
  root * /proof
  file_server
}
CONFIG
cat > "$TMP/proxy.caddy" <<CONFIG
{
  admin off
  skip_install_trust
  auto_https disable_redirects
}
http://127.0.0.1:8080 {
  encode zstd gzip
  reverse_proxy $UPSTREAM:8080
}
https://localhost:8443 {
  tls internal
  encode zstd gzip
  reverse_proxy $UPSTREAM:8080
}
CONFIG
docker network create "$NETWORK" >/dev/null
docker run -d --pull never --name "$UPSTREAM" --network "$NETWORK" \
  -v "$TMP/site:/proof:ro" -v "$TMP/upstream.caddy:/etc/caddy/Caddyfile:ro" "$CADDY_IMAGE" >/dev/null
docker run -d --pull never --name "$PROXY" --network "$NETWORK" \
  -p 127.0.0.1::8080 -p 127.0.0.1::8443 \
  -v "$TMP/proxy.caddy:/etc/caddy/Caddyfile:ro" "$CADDY_IMAGE" >/dev/null
HTTP_ENDPOINT="$(docker port "$PROXY" 8080/tcp)"
TLS_ENDPOINT="$(docker port "$PROXY" 8443/tcp)"
case "$HTTP_ENDPOINT" in 127.0.0.1:*) ;; *) exit 1 ;; esac
case "$TLS_ENDPOINT" in 127.0.0.1:*) ;; *) exit 1 ;; esac
TLS_PORT="${TLS_ENDPOINT##*:}"
for attempt in $(seq 1 30); do
  if curl --noproxy '*' -fsS --max-time 2 "http://$HTTP_ENDPOINT/" -o "$TMP/http.html" 2>/dev/null &&
     docker cp "$PROXY:/data/caddy/pki/authorities/local/root.crt" "$TMP/root.crt" >/dev/null 2>&1 &&
     curl --noproxy '*' -fsS --max-time 2 --resolve "localhost:$TLS_PORT:127.0.0.1" \
       --cacert "$TMP/root.crt" --compressed "https://localhost:$TLS_PORT/" -o "$TMP/tls.html" 2>/dev/null; then
    break
  fi
  [ "$attempt" -lt 30 ] || { docker logs "$PROXY" >&2; exit 1; }
  sleep 1
done
cmp "$TMP/http.html" "$TMP/site/index.html"
cmp "$TMP/tls.html" "$TMP/site/index.html"
curl --noproxy '*' -fsS --max-time 5 -H 'Accept-Encoding: gzip' \
  -D "$TMP/headers" "http://$HTTP_ENDPOINT/" -o "$TMP/compressed"
grep -qi '^content-encoding: gzip' "$TMP/headers"
gzip -dc "$TMP/compressed" | cmp - "$TMP/site/index.html"
echo 'HARDENED_CADDY_CONFIG_TLS_PROXY_COMPRESSION_OK'

# The AWS CLI version is tested without any credentials or external requests.
docker run --rm --pull never --network none "$AWS_IMAGE" --version
echo 'HARDENED_AWS_CLI_VERSION_OK'
