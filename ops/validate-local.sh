#!/bin/sh
set -eu

ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)"
cd "$ROOT"

export APP_ENV="${APP_ENV:-test}"
export APP_DEBUG="${APP_DEBUG:-0}"
export APP_SECRET="${APP_SECRET:-local-validation-only-secret}"
export DATABASE_URL="${DATABASE_URL:-postgresql://fartura:fartura@127.0.0.1:5432/fartura?serverVersion=17&charset=utf8}"
export REDIS_URL="${REDIS_URL:-redis://127.0.0.1:6379}"
export MESSENGER_TRANSPORT_DSN="${MESSENGER_TRANSPORT_DSN:-doctrine://default?queue_name=async}"
export AWS_REGION="${AWS_REGION:-auto}"
export AWS_ENDPOINT_URL="${AWS_ENDPOINT_URL:-https://ci.invalid.r2.cloudflarestorage.com}"
export AWS_S3_BUCKET="${AWS_S3_BUCKET:-fartura-validation}"
export AWS_ACCESS_KEY_ID="${AWS_ACCESS_KEY_ID:-validation-access-key}"
export AWS_SECRET_ACCESS_KEY="${AWS_SECRET_ACCESS_KEY:-validation-secret-key}"
export MAILER_MODE="${MAILER_MODE:-php_mail}"
export MAILER_FROM="${MAILER_FROM:-no-reply@localhost}"
export FARTURA_METRICS_TOKEN="${FARTURA_METRICS_TOKEN:-local-validation-metrics-token}"

printf '%s\n' '== Shell syntax and metrics contract tests =='
sh -n ops/monitor-production.sh
sh -n ops/check-observability-metrics.sh
sh -n ops/verify-observability.sh
sh tests/Ops/observability-metrics.test.sh
sh tests/Ops/production-monitor.test.sh

printf '%s\n' '== Composer and application configuration =='
composer validate --strict --no-check-publish
php bin/console lint:yaml config
php bin/console lint:twig templates
php bin/console lint:container
php bin/console doctrine:schema:validate --skip-sync

printf '%s\n' '== Code style, static analysis, tests and architecture =='
vendor/bin/php-cs-fixer fix --dry-run --diff
vendor/bin/phpstan analyse
vendor/bin/phpunit
vendor/bin/deptrac analyse --config-file=deptrac.yaml

printf '%s\n' 'Local core validation passed.'
