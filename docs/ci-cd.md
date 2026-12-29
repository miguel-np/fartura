# Integración continua y despliegue (CI/CD)

## Controles obligatorios

El [workflow CI](../.github/workflows/ci.yml) se ejecuta en cada PR, cada push a `main`, por ejecución manual y semanalmente (lunes, 05:15 UTC). Primero se verifican las herramientas nativas; los siguientes trabajos solo pueden usar los binarios del intento exacto. El control obligatorio `quality` solo es satisfactorio cuando todos los trabajos han finalizado correctamente.

| Trabajo de GitHub Actions | Controles |
| --- | --- |
| Repository checks | actionlint, Gitleaks sobre el historial Git, ESLint y Stylelint sin avisos, contratos CSS y del reporter de navegador, auditorías de npm y OSV de los bloqueos Composer/npm, ShellCheck, sintaxis shell, observabilidad y reglas de dominio. |
| PHP quality and database tests | Composer estricto y auditoría, instalación bloqueada, PostgreSQL/Redis aislados y escaneados, lint de Symfony/PHP, mapeo Doctrine, migración limpia y desde esquema histórico, restauración aislada, PHP-CS-Fixer, PHPStan nivel 8, PHPUnit con cobertura y Deptrac. |
| Browser tests | Dependencias npm bloqueadas, PostgreSQL/Redis/Caddy escaneados, usuarios y recetas sintéticos, AssetMapper preparado y suite Playwright completa. Una suite vacía, una prueba omitida, un fallo esperado o un caso inestable no se considera aprobado. |
| Production image and smoke test | Validación de Compose, construcción y escaneo de las imágenes antes de su uso, Trivy para sistema y bibliotecas en todas las severidades (incluidas las vulnerabilidades sin parche), identidad de imagen, inventarios, arranque del stack, portada, `/health/ready` y sonda de runtime compartido. |
| Hardened service images (amd64/arm64) | Compilación nativa de Caddy, PostgreSQL y Redis fijados, AWS CLI fijado, escaneos actualizados e identidad exacta; validación de privilegios, restauración, autenticación, persistencia, TLS, proxy y compresión. |
| Hardened CI toolchain (amd64/arm64) | Compilación nativa de Compose, actionlint, Gitleaks y Trivy desde fuentes y dependencias bloqueadas con Go 1.27.5. SHA-256, arquitectura, inventario, OSV independiente, control positivo no ejecutado y pruebas reales de lint, secretos y stack PostgreSQL/Redis. |
| quality | Confirmación agregada de los ocho trabajos anteriores. |

Los informes JUnit y de cobertura se publican como artefactos. En fallos de navegador o del stack de producción se conservan diagnósticos durante siete días cuando el almacenamiento de artefactos está disponible. Los fallos al subir diagnósticos no ocultan el problema principal.

Node.js y npm se fijan en `.node-version` y `package.json`; instalar herramientas con `npm ci`. Los controles locales relevantes son `npm run lint:js`, `npm run lint:css`, `npm run test:ci-contracts` y `npm run check:css-contracts`. Los límites de complejidad, anidamiento y longitud de funciones JavaScript se ajustan al alcance de los componentes y los recorridos E2E existentes. PHP exige al menos un 71,5 % de cobertura de líneas ejecutables de la suite completa, y Deptrac verifica las dependencias entre módulos. SOLID y Clean Code también requieren revisión cualitativa; una métrica no los certifica por sí sola.

Las comprobaciones de rendimiento en navegador reproducen la compresión de producción mediante el proxy Caddy dedicado (`E2E_PERFORMANCE_BASE_URL`), con límites de transferencia de 20 KiB para CSS principal, 12 KiB para scripts y 24 KiB para CSS total, además de un límite de crecimiento de `app.css` sin comprimir. Consulta [pruebas frontend](frontend-testing.md) para interpretar las métricas y preparar una base aislada con `APP_ENV=test` y `php tests/E2E/prepare.php`.

El workflow **CI** permite verificar manualmente el HEAD de `main` mediante **Run workflow**. Antes de registrar evidencia de una release, comprueba el SHA exacto y el resultado de `quality`.

## Imágenes y herramientas verificadas

La imagen de aplicación se construye a partir de [Dockerfile](../Dockerfile) y `composer.lock`, igual que en el procedimiento de release. Se aplican las actualizaciones de paquetes de la distribución Alpine fijada antes de instalar las dependencias de compilación de PHP. El override [compose.ci.yaml](../compose.ci.yaml) solo cambia los puertos publicados a loopback temporal; la configuración real de producción se valida por separado. CI comprueba Caddy desde su contenedor y desde el puerto HTTP del runner.

Las recetas en `docker/hardened` se usan en desarrollo, CI y producción; `tools/hardened` contiene las fuentes de bloqueo y los manifiestos de los ejecutables aprobados. Los dos trabajos nativos verifican arquitectura y SHA-256 antes de ejecutar herramientas y repiten escaneos y pruebas de comportamiento incluso con caché. Los trabajos dependientes comprueban commit, ejecución, intento, arquitectura y hashes del artefacto. Un reintento parcial de otro intento no puede reutilizar un artefacto anterior; reejecuta el workflow completo cuando sea necesario.

Trivy comprueba inventarios reales en todas las severidades; OSV consulta independientemente los módulos Go enlazados en los ejecutables e imágenes escaneados. Un aviso o una consulta incompleta bloquean la verificación. El escáner vulnerable original sirve únicamente como control positivo de detección de Trivy y OSV; nunca se ejecuta.

`make tools` instala las herramientas verificadas en un directorio privado del proyecto. Antes de cambiar una release, `ops/deploy.sh` verifica o construye el paquete de herramientas correspondiente en el VPS. Las cachés se identifican por el manifiesto exacto, con comprobación nativa y de SHA-256; la aceptación requiere base de vulnerabilidades actualizada y comprobación OSV. Los scripts de operaciones no recurren a un Compose o Trivy global sin verificar. Una operación de lectura puede usar individualmente el binario verificado que necesita; la imposibilidad de escanear no autoriza eludir controles ni eliminar un dump conservado.

La política de versiones y compatibilidad vive en [desarrollo](development.md#política-de-versiones). PostgreSQL 17 y Redis 7.4 conservan sus formatos de datos y siguen bajo soporte; una actualización mayor exige validar compatibilidad y recuperación en un entorno aislado. Docker Engine y el sistema operativo real se mantienen por separado; los escaneos del repositorio no acreditan el estado del host. ShellCheck tiene checksum fijado, pero no se presenta la ausencia de inventario Go como prueba de seguridad de sus dependencias.

## Protección de main

- Integración exclusivamente mediante PR.
- El control GitHub Actions `quality` debe pasar.
- No se permite eludir las reglas configuradas, incluidos administradores; tampoco force-push ni eliminación de `main`.

Las reglas de aprobación y Code Owners se gestionan en GitHub. Revisar la política si se amplía el equipo. La revisión de código nunca se sustituye por el resultado de un analizador.

## Despliegue de producción

El [workflow de despliegue](../.github/workflows/deploy-production.yml) es manual:

1. Se selecciona desde `main` e introduce un SHA exacto de 40 caracteres.
2. Verifica que el commit pertenece al historial de `main` y contiene las políticas de imágenes y herramientas verificadas.
3. Exige una ejecución de CI de push satisfactoria para ese commit y verifica que el último CI relevante de main ha recibido exactamente los nueve resultados requeridos, incluido `quality`, correctos para el mismo intento y SHA.
4. Accede al entorno `production`, sujeto a sus reglas de aprobación.
5. Conecta al VPS mediante SSH con identidad del servidor fijada en `known_hosts` y ejecuta `ops/deploy.sh`.

El entorno `production` debe proporcionar `PRODUCTION_SSH_HOST`, `PRODUCTION_SSH_USER`, `PRODUCTION_SSH_PRIVATE_KEY`, `PRODUCTION_SSH_KNOWN_HOSTS` y, opcionalmente, `PRODUCTION_ROOT` si la raíz no es `/opt/fartura`. El workflow no contiene secretos de aplicación: el VPS lee su configuración externa en `/opt/fartura/.env`.

La validación de GitHub no sustituye los escaneos actualizados de imágenes en el host, las reglas de aprobación ni la aceptación real. Consulta [operaciones](operations.md).

## Rollback y recuperación

`ops/deploy.sh` solo cambia `current` tras preparar la release y conservar un dump previo cuando existe una instalación. Si el arranque falla después del cambio, la trampa de error conserva la copia y no inicia imágenes antiguas automáticamente.

`ops/rollback.sh` es el camino explícito de rollback de aplicación: rechaza imágenes antiguas o vulnerables y revisiones con política de herramientas incompatible, sin descargar ni reconstruir imágenes no verificadas. Si la release anterior usa otra política, prepara una release de recuperación verificada. El rollback no revierte el esquema de PostgreSQL; sigue la [guía de recuperación](recovery.md).

## Mantenimiento continuo

Dependabot revisa Composer, npm, GitHub Actions, bases de imágenes fijadas y la imagen remota de copias. Las etiquetas locales de Compose no son imágenes de registro. El [inventario Go](../.github/workflows/go-lock-inventory.yml) se ejecuta semanalmente (lunes, 06:45 UTC), manualmente o en PRs que cambien las rutas configuradas. Revisa los seis grafos de dependencias de fuentes externas mediante `go list -m -u`, sin editar los bloqueos ni ejecutar `go mod tidy` sobre directorios sin código fuente.

Los avisos de grafos resueltos se registran aparte de las dependencias realmente enlazadas; las actualizaciones disponibles son candidatas a una revisión de compatibilidad. Un aviso de un módulo no utilizado o de pruebas upstream no demuestra exposición del ejecutable. En cambio, un aviso en un módulo enlazado bloquea el CI. Los cambios de bloqueos Go requieren comprobar también los SHA-256 de los Dockerfiles y los inventarios esperados de binarios. No se eliminan requisitos para simular una actualización ni se relajan controles para integrar una dependencia.

El CI valida el artefacto y el procedimiento automatizado. La puesta en producción real requiere un VPS configurado, DNS, secretos, permisos y comprobaciones operativas; su estado se mantiene separado en el [roadmap](roadmap.md).
