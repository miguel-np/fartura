#!/bin/sh
set -eu

if [ "${APP_ENV:-}" = "prod" ]; then
    case "${APP_SECRET:-}" in
        "" | "replace-me" | "replace-with-random-secret" | "build-only-secret")
            echo "Failed to start: APP_SECRET must be a random value when APP_ENV=prod." >&2
            exit 1
            ;;
    esac
fi

if [ -n "${REDIS_SESSION_HOST:-}" ]; then
    redis_host="${REDIS_SESSION_HOST}"
    redis_port="${REDIS_SESSION_PORT:-6379}"
    redis_database="${REDIS_SESSION_DATABASE:-1}"
    auth_query=""

    if [ -n "${REDIS_SESSION_AUTH:-}" ]; then
        encoded_auth="$(php -r 'echo rawurlencode(getenv("REDIS_SESSION_AUTH"));')"
        auth_query="&auth=${encoded_auth}"
    fi

    session_ini="/tmp/fartura-conf.d/zz-fartura-session.ini"
    (umask 077; cat > "$session_ini" <<EOF
session.save_handler = redis
session.save_path = "tcp://${redis_host}:${redis_port}?database=${redis_database}${auth_query}"
redis.session.locking_enabled = 1
redis.session.lock_expire = 60
redis.session.lock_wait_time = 10000
redis.session.lock_retries = 150
EOF
    )
    chmod 0640 "$session_ini"
fi

exec "$@"