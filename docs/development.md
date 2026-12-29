# Desarrollo

## Requisitos

PHP 8.5.14, Composer 2.11.4, Docker Engine en Linux AMD64 o ARM64, Python 3, Git, curl, flock y las utilidades de verificación SHA-256. Compose y Trivy se preparan en el directorio privado del proyecto con `make tools`, sin instalar binarios globales; la primera compilación requiere conexión a las fuentes fijadas y espacio suficiente. Los servicios locales utilizan PostgreSQL 17.12 y Redis 7.4.12 con las imágenes endurecidas del proyecto. Composer resuelve el fichero de bloqueo con PHP 8.5.14. Los componentes del framework Symfony se mantienen en la rama 7.4 LTS; las dependencias con versiones independientes conservan sus propios ciclos de actualización.

## Arranque

```bash
cp .env.example .env.local
composer install
make up
php bin/console about
```

`make up` verifica o prepara primero las herramientas fijadas. El arranque compila las imágenes locales fijadas en el repositorio, verifica todas las severidades con una base de vulnerabilidades actualizada y arranca los servicios sin reconstruir ni descargar imágenes alternativas. Los volúmenes de datos conservan los mismos nombres y rutas.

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

## Herramientas de agente

- **CodeGraph**: grafo de código 100% local expuesto como servidor MCP en `opencode.json`.
  Requiere el CLI en PATH y un índice por proyecto (`codegraph init -y`, genera `.codegraph/`,
  ignorado por git). Telemetría desactivada (`codegraph telemetry off`). El servidor MCP se
  auto-sincroniza al editar archivos; para reindexar a mano: `codegraph sync`.
- **Ponytail**: skills de opencode versionadas en `.opencode/skills/` (cambio mínimo, review y audit).
  Opcionales y bajo demanda; no sustituyen este AGENTS.md ni el Definition of Done.
- **rtk**: plugin global de opencode que reescribe comandos bash para recortar tokens de salida;
  falla en abierto si el binario no está en PATH. Requiere opencode >= 1.18.29 y `rtk` en `~/.local/bin`.
- Evaluado y descartado: `caveman` (el proxy solapa con rtk en compresión de entrada y su skill con
  Ponytail en reducción de salida).
