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

## Make

El `Makefile` de la raíz autodocumenta todos los comandos del proyecto (`make help`).

- `make setup`: instalación completa del entorno (env, dependencias, Docker, base de datos y migraciones).
- `make up` / `make down` / `make logs S=database`: ciclo de vida de los servicios de desarrollo.
- `make test`, `make test-unit`, `make test-integration`, `make test-functional`: suites de PHPUnit.
- `make qa`: quality gate sin tests; `make ci`: replica el pipeline de CI en local.
- `make console CMD="debug:router"`: acceso directo a `bin/console`.
- `make deploy SHA=<commit-sha>` y `make rollback`: operaciones de release del VPS.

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
