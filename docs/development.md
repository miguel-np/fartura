# Desarrollo

## Requisitos

PHP 8.3+, Composer 2, Docker, PostgreSQL y Redis.

## Arranque

```bash
cp .env.example .env.local
composer install
docker compose up -d
php bin/console about
```

## Checks

```bash
composer validate --strict
composer audit
vendor/bin/php-cs-fixer fix --dry-run --diff
vendor/bin/phpstan analyse
vendor/bin/phpunit
vendor/bin/deptrac analyse --config-file=deptrac.yaml
```

## Migraciones

Todo cambio de schema se expresa mediante migraciones y se prueba desde una base limpia.

## PR

Toda PR funcional queda asociada a una Issue y describe problema, solución, impacto, migraciones, seguridad y tests.
