# CI/CD

## Controles de CI

[El flujo de CI](../.github/workflows/ci.yml) se activa con las PR y los pushes a `main`. El job `quality` incluye:

1. Validación de contratos CSS, búsqueda de secretos con Gitleaks y pruebas de los scripts de observabilidad.
2. Instalación desde `composer.lock`, auditoría de dependencias, lint de Symfony, PHP-CS-Fixer, PHPStan, PHPUnit y Deptrac.
3. Migraciones en PostgreSQL nuevo y actualización desde un esquema histórico, incluida la conversión de autoría. El flujo ensaya también una restauración y valida el mapeo de Doctrine.
4. Auditoría de dependencias de Node y pruebas de navegador con Playwright y Chromium.
5. Validación de Compose, construcción de la imagen de producción y análisis de vulnerabilidades altas y críticas con Trivy.
6. Arranque de PostgreSQL, Redis, PHP-FPM, Messenger y Caddy. Las comprobaciones incluyen portada, readiness y una sonda del runtime y del worker.

GitHub Actions conserva los diagnósticos de Playwright o del entorno de producción si fallan sus comprobaciones. Consulta el resultado del job para el SHA exacto. El [estado de la validación de CI](roadmap.md#validación-automatizada-y-producto) se mantiene en el roadmap.

## Integración en main

Abre una PR contra `main` y verifica que `quality` termine correctamente antes de fusionarla. Las reglas efectivas se administran en GitHub. La comprobación de su aplicación está registrada en [#289](https://github.com/miguel-np/fartura/issues/289).

## Despliegue de producción

[El flujo de despliegue](../.github/workflows/deploy-production.yml) se ejecuta manualmente desde `main`. Recibe un SHA de 40 caracteres, comprueba que coincida con el commit descargado y exige que sea ancestro de `origin/main`. El job de despliegue usa el entorno `production`, verifica la identidad SSH del VPS con el fichero `known_hosts` y ejecuta [`ops/deploy.sh`](../ops/deploy.sh).

El entorno `production` debe proporcionar estos secretos:

- `PRODUCTION_SSH_HOST`
- `PRODUCTION_SSH_USER`
- `PRODUCTION_SSH_PRIVATE_KEY`
- `PRODUCTION_SSH_KNOWN_HOSTS`
- `PRODUCTION_ROOT` cuando el directorio raíz difiera de `/opt/fartura`

Configura las aprobaciones del entorno en GitHub si forman parte del proceso de despliegue. Antes de ejecutar el flujo, comprueba que el SHA aprobado pasó CI. Los secretos de PHP y de los servicios se leen en el VPS desde `/opt/fartura/.env`.

## Rollback

El script enlaza `current` a la nueva release antes de construirla. Si falla con una release anterior disponible, intenta restaurar el enlace y volver a levantar el entorno anterior. Para un rollback manual utiliza [`ops/rollback.sh`](../ops/rollback.sh) y comprueba la compatibilidad con el esquema PostgreSQL vigente. Una recuperación de datos sigue el [procedimiento de restauración](recovery.md).

Consulta [operaciones](operations.md) para los requisitos del VPS y la verificación posterior al despliegue.
