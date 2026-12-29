# Desarrollo

## Requisitos

PHP 8.5.14, Composer 2.11.4, Docker Engine en Linux AMD64 o ARM64, Python 3, Git, curl, flock y las utilidades de verificación SHA-256. Compose y Trivy se preparan en el directorio privado del proyecto con `make tools`, sin instalar binarios globales; la primera compilación requiere conexión a las fuentes fijadas y espacio suficiente. Los servicios locales utilizan PostgreSQL 17.12 y Redis 7.4.12 con las imágenes endurecidas del proyecto. Composer resuelve el fichero de bloqueo con PHP 8.5.14. Los componentes del framework Symfony se mantienen en la rama 7.4 LTS; las dependencias con versiones independientes conservan sus propios ciclos de actualización.

## Política de versiones

| Componente | Referencia que fija la versión |
| --- | --- |
| PHP, Composer y extensiones | `.php-version`, `composer.json`, `Dockerfile` y comprobaciones de CI. |
| Symfony, Doctrine, bibliotecas y herramientas PHP | `composer.json` y `composer.lock`; resolver en la rama LTS compatible. |
| Node.js, npm y herramientas frontend | `.node-version`, `package.json` y `package-lock.json`; usar Node LTS. |
| JavaScript servido por AssetMapper | `importmap.php`, separado de las herramientas npm. |
| Imágenes de servicios y copias | `docker/hardened`, Compose y `ops/runtime-images.sh`; versiones y digests fijados. |
| Compose, actionlint, Gitleaks y Trivy | `scripts/build_hardened_tools.sh`, `tools/hardened/*/go.mod`, `go.sum` y manifiestos nativos aprobados. |
| GitHub Actions y ShellCheck | SHA de cada acción y checksum de ShellCheck en los workflows. |

Preferir versiones estables recientes o LTS que mantengan compatibilidad y cobertura. Los cambios de rama mayor de PostgreSQL o Redis requieren un ensayo aislado de compatibilidad y recuperación; la disponibilidad de una versión nueva por sí sola no justifica migrar datos. La versión de PHP también debe tener soporte estable de las extensiones necesarias, incluido Xdebug para cobertura. En la revisión del 29 de diciembre de 2026 se conserva PHP 8.5.14 porque la versión estable de Xdebug 3.5.3 todavía no admite PHP 8.6; actualizar al siguiente runtime solo cuando la extensión sea estable y pase el CI completo. Las auditorías de dependencias y las compilaciones de imágenes comprueban vulnerabilidades conocidas con información actualizada, no garantizan la ausencia absoluta de vulnerabilidades futuras. El sistema operativo y Docker Engine del VPS son responsabilidades externas que se verifican en el servidor real.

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

Son herramientas opcionales externas al runtime y a las dependencias de la aplicación. Versiones de referencia verificadas el 29 de diciembre de 2026:

- **OpenCode 2.6.7**: CLI oficial `@opencode/cli`. El usuario controla su instalación y proveedor de modelos.
- **CodeGraph 1.6.7**: grafo de código local mediante MCP en `opencode.json`. El CLI debe estar en PATH. `codegraph init -y` genera el índice `.codegraph/` (ignorado por Git); el servidor se sincroniza al editar archivos y `codegraph sync` permite reindexar. La configuración de este proyecto desactiva la telemetría de su servidor con `--no-telemetry`.
- **Ponytail 5.4.0**: seis skills versionadas en `.opencode/skills/` con procedencia y licencia MIT documentadas. No se incluyen los plugins ni los hooks globales del proveedor. Las skills son opcionales y se subordinan a `AGENTS.md`, los permisos y los controles de calidad del proyecto.
- **RTK 1.4.0**: herramienta externa opcional para reducir tokens de salida. Su integración oficial soporta OpenCode 2.x y OpenCode 1.x desde 1.18.29. La configuración global, si ya existe, se mantiene fuera del repositorio. No sustituye a la salida completa requerida para verificar errores, seguridad o resultados de CI.

El repositorio no instala estas herramientas globalmente ni modifica preferencias o credenciales de un agente. Las actualizaciones de sus versiones se revisan de forma separada del runtime.
