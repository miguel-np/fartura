# Desarrollo

## Requisitos

- PHP 8.5.14 y Composer 2.11.4. Las extensiones necesarias se declaran en `composer.json`; incluye `gd`, `intl`, `mbstring`, `pdo_pgsql`, `redis` y `sodium`. Comprueba la instalación con `composer check-platform-reqs`. Para la cobertura local utiliza Xdebug compatible.
- Node.js 26.15.1 LTS y npm 12.2.3 para las herramientas frontend; las versiones se fijan en `.node-version` y `package.json`.
- Make, Docker Engine en Linux AMD64 o ARM64, Python 3, Git, curl, flock y utilidades de verificación SHA-256. Compose y Trivy se preparan en el directorio privado del proyecto con `make tools`, sin instalar binarios globales. La primera compilación requiere conexión a las fuentes fijadas y espacio suficiente.
- PostgreSQL 17.12 y Redis 7.4.12 se ejecutan en las imágenes endurecidas del proyecto. Symfony se mantiene en 7.4 LTS.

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

Versiones de referencia para desarrollo y CI: PHP 8.5.14, Composer 2.11.4, Symfony 7.4 LTS, PostgreSQL 17.12, Redis 7.4.12, Caddy 2.11.9, Node.js 26.15.1 LTS, npm 12.2.3 y Playwright 1.66.1. Las herramientas de infraestructura fijadas incluyen AWS CLI 2.44.9, Go 1.27.5, Compose 5.8.1, actionlint 1.7.12, Gitleaks 8.30.1, Trivy 0.77.0 y ShellCheck 0.12.0. Las fuentes y bloqueos prevalecen sobre este resumen y deben actualizarse juntos.

Preferir versiones estables recientes o LTS que mantengan compatibilidad y cobertura. Los cambios de rama mayor de PostgreSQL o Redis requieren un ensayo aislado de compatibilidad y recuperación; la disponibilidad de una versión nueva por sí sola no justifica migrar datos. La versión de PHP también debe tener soporte estable de las extensiones necesarias, incluido Xdebug para cobertura. En la revisión del 29 de diciembre de 2026 se conserva PHP 8.5.14 porque la versión estable de Xdebug 3.5.3 todavía no admite PHP 8.6; actualizar al siguiente runtime solo cuando la extensión sea estable y pase el CI completo. Las auditorías de dependencias y las compilaciones de imágenes comprueban vulnerabilidades conocidas con información actualizada, no garantizan la ausencia absoluta de vulnerabilidades futuras. El sistema operativo y Docker Engine del VPS son responsabilidades externas que se verifican en el servidor real.

## Arranque

Desde la raíz del repositorio, crea la configuración local únicamente si no existe:

```bash
make env
php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
```

Guarda el valor aleatorio como `APP_SECRET` en `.env.local`. Si ya tienes una instalación, conserva su clave; consulta [el procedimiento de correo cifrado](messenger-idempotency.md#correo-transaccional-asíncrono) antes de rotarla. No incluyas secretos en Git. Configura los valores `AWS_*` para usar la subida de imágenes y el transporte de correo si necesitas entregar mensajes.

```bash
make setup
make about
php -S 127.0.0.1:8000 -t public public/index.php
```

Visita <http://127.0.0.1:8000/es>. El objetivo `make setup` prepara las dependencias, las herramientas fijadas, los servicios y la base de datos. `make up` construye y escanea las imágenes locales antes de arrancarlas; no descarga imágenes alternativas ni cambia los volúmenes de datos. Para procesar imágenes y correo encolado, ejecuta `make worker` en otra terminal.

Para las comprobaciones frontend, desde la raíz ejecuta `npm ci`. Consulta [pruebas de navegador](frontend-testing.md) para preparar una base de datos aislada y Chromium.

## Make

El `Makefile` de la raíz autodocumenta todos los comandos del proyecto (`make help`).

- `make setup`: instalación completa del entorno (env, dependencias, Docker, base de datos y migraciones).
- `make up` / `make down` / `make logs S=database`: ciclo de vida de los servicios de desarrollo.
- `make test`, `make test-unit`, `make test-integration`, `make test-functional`: suites de PHPUnit.
- `make qa`: quality gate sin tests; `make ci`: ejecuta los controles de PHP y base de datos en local (CI añade los restantes).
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

Todo cambio de esquema se expresa mediante migraciones. Revisa las migraciones generadas y prueba tanto una base limpia como una actualización desde el esquema anterior cuando proceda. Usa una base desechable para comprobaciones que escriban datos.

## PR

Toda PR funcional queda asociada a una Issue y describe problema, solución, impacto, migraciones, seguridad y tests.

## Herramientas de agente

Son herramientas opcionales externas al runtime y a las dependencias de la aplicación. Versiones de referencia verificadas el 29 de diciembre de 2026:

- **OpenCode 2.6.7**: CLI oficial `@opencode/cli`. El usuario controla su instalación y proveedor de modelos.
- **CodeGraph 1.6.7**: grafo de código local mediante MCP en `opencode.json`. El CLI debe estar en PATH. `codegraph init -y` genera el índice `.codegraph/` (ignorado por Git); el servidor se sincroniza al editar archivos y `codegraph sync` permite reindexar. La configuración de este proyecto desactiva la telemetría de su servidor con `--no-telemetry`.
- **Ponytail 5.4.0**: seis skills versionadas en `.opencode/skills/` con procedencia y licencia MIT documentadas. No se incluyen los plugins ni los hooks globales del proveedor. Las skills son opcionales y se subordinan a `AGENTS.md`, los permisos y los controles de calidad del proyecto.
- **RTK 1.4.0**: herramienta externa opcional para reducir tokens de salida. Su integración oficial soporta OpenCode 2.x y OpenCode 1.x desde 1.18.29. La configuración global, si ya existe, se mantiene fuera del repositorio. No sustituye a la salida completa requerida para verificar errores, seguridad o resultados de CI.

El repositorio no instala estas herramientas globalmente ni modifica preferencias o credenciales de un agente. Las actualizaciones de sus versiones se revisan de forma separada del runtime.
