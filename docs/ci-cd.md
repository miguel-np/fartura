# Integración continua (CI)

## Controles obligatorios

El [workflow CI](../.github/workflows/ci.yml) se ejecuta en cada PR, cada push a `main`, por ejecución manual y semanalmente (lunes, 05:15 UTC). Las comprobaciones del repositorio se ejecutan en paralelo con las verificaciones de herramientas nativas. Los trabajos que usan esas herramientas comprueban los binarios del intento exacto. El control obligatorio `quality` solo es satisfactorio cuando todos los trabajos han finalizado correctamente.

| Trabajo de GitHub Actions | Controles |
| --- | --- |
| Repository checks | ESLint y Stylelint sin avisos, contratos de CSS y JavaScript, pruebas de scripts de CI y operaciones, auditorías de npm y OSV de los bloqueos Composer/npm, ShellCheck, sintaxis shell, observabilidad y reglas de dominio. |
| PHP quality and database tests | Composer estricto y auditoría, instalación bloqueada, PostgreSQL/Redis aislados y escaneados, lint de Symfony/PHP, mapeo Doctrine, migración limpia y desde esquema histórico, restauración aislada, PHP-CS-Fixer, PHPStan nivel 8 general y nivel 10 en ámbitos consolidados, PHPUnit con cobertura y Deptrac. |
| Browser tests | Dependencias npm bloqueadas, PostgreSQL/Redis/Caddy escaneados, usuarios y recetas sintéticos, AssetMapper preparado y suite Playwright completa. Una suite vacía, una prueba omitida, un fallo esperado o un caso inestable no se considera aprobado. |
| Production image and smoke test | Validación de Compose, construcción y escaneo de imágenes de producción, identidad de imagen, inventarios, arranque, `/health/ready`, sonda de runtime y [carga de capacidad](load-testing.md). |
| Hardened service images (amd64/arm64) | Compilación nativa de Caddy, PostgreSQL y Redis fijados, AWS CLI fijado, escaneos actualizados e identidad exacta; validación de privilegios, restauración, autenticación, persistencia, TLS, proxy y compresión. |
| Hardened CI toolchain (amd64/arm64) | Compilación nativa de Compose, actionlint, Gitleaks, Trivy y k6 desde fuentes y dependencias bloqueadas con Go 1.27.5. SHA-256, arquitectura, inventario, OSV independiente, control positivo no ejecutado lint de workflows con actionlint y ShellCheck, escaneo Gitleaks sobre el historial Git completo, pruebas de detección, ejecución local sintética de k6 y verificación del stack PostgreSQL/Redis. |
| quality | Confirmación agregada de los ocho trabajos anteriores. |

Los informes JUnit y de cobertura se publican como artefactos. En fallos de navegador o del stack de producción se conservan diagnósticos durante siete días cuando el almacenamiento de artefactos está disponible. Los fallos al subir diagnósticos no ocultan el problema principal.

Node.js y npm se fijan en `.node-version` y `package.json`; instalar herramientas con `npm ci`. Los controles locales relevantes son `npm run lint:js`, `npm run lint:css`, `npm run test:ci-contracts` y `npm run check:css-contracts`. Los límites de complejidad, anidamiento y longitud de funciones JavaScript se ajustan al alcance de los componentes y los recorridos E2E existentes. PHP exige al menos un 85,0 % de cobertura de líneas ejecutables de la suite completa (comparación exacta del cociente, sin redondeo), y Deptrac verifica las dependencias entre módulos y la independencia del dominio respecto a adaptadores y bibliotecas externas. SOLID y Clean Code también requieren revisión cualitativa; una métrica no los certifica por sí sola.

Las comprobaciones de rendimiento en navegador reproducen la compresión de producción mediante el proxy Caddy dedicado (`E2E_PERFORMANCE_BASE_URL`), con límites de transferencia de 20 KiB para CSS principal, 12 KiB para scripts y 24 KiB para CSS total, además de un límite de crecimiento de `app.css` sin comprimir. Consulta [pruebas frontend](frontend-testing.md) para interpretar las métricas y preparar una base aislada con `APP_ENV=test` y `php tests/E2E/prepare.php`.

El workflow **CI** permite verificar manualmente el HEAD de `main` mediante **Run workflow**. Comprueba el SHA exacto y el resultado de `quality`.

## Imágenes y herramientas verificadas

Los trabajos que usan Docker instalan Docker Engine 29.10.2 desde el repositorio APT firmado de Docker para Ubuntu. Antes de construir o iniciar contenedores, comprueban que el cliente y el daemon activo local ejecutan esa versión. Si la instalación ya ha activado la versión fijada, no reinician el servicio innecesariamente; si no está disponible, aplican una recuperación acotada y publican diagnósticos del servicio. Una versión diferente o un daemon indisponible bloquean el trabajo. La [versión fijada](../.github/actions/setup-docker/action.yml) incorpora las correcciones de seguridad de Docker Engine publicadas hasta la [versión 29.8.2](https://docs.docker.com/engine/release-notes/29/#2982) que motivaron este cambio.

La imagen de aplicación se construye a partir de [Dockerfile](../Dockerfile) y `composer.lock`. Se aplican las actualizaciones de paquetes de la distribución Alpine fijada antes de instalar las dependencias de compilación de PHP. El override [compose.ci.yaml](../compose.ci.yaml) publica puertos temporales de Caddy en loopback y conecta la app y el worker a un emulador S3 en una red interna. CI valida también el modelo de producción y comprueba Caddy desde el contenedor y desde el runner. Antes de ejecutar el emulador S3, construye Moto 5.2.7 desde Python 3.13.18/Alpine fijado por digest, con ruedas PyPI bloqueadas por SHA-256, y verifica el inventario Alpine/Python y el mismo control de vulnerabilidades de todas las severidades que para las demás imágenes. El inventario Python debe coincidir exactamente con las 55 ruedas del lock y se consulta también OSV, sin excepciones. El emulador queda separado de la imagen de producción.

Las recetas en `docker/hardened` se usan en desarrollo, CI y producción; `tools/hardened` contiene las fuentes de bloqueo y los manifiestos de los ejecutables aprobados. Los dos trabajos nativos verifican arquitectura y SHA-256 antes de ejecutar herramientas y repiten escaneos y pruebas de comportamiento incluso con caché. Los trabajos dependientes comprueban commit, ejecución, intento, arquitectura y hashes del artefacto. Un reintento parcial de otro intento no puede reutilizar un artefacto anterior; reejecuta el workflow completo cuando sea necesario.

Trivy comprueba inventarios reales en todas las severidades; OSV consulta independientemente los módulos Go enlazados en los ejecutables e imágenes escaneados. Un aviso aplicable o una consulta incompleta bloquean la verificación. El escáner vulnerable original sirve únicamente como control positivo de detección de Trivy y OSV; nunca se ejecuta.

Para [GHSA-fjhj-hvgg-j937](https://github.com/advisories/GHSA-fjhj-hvgg-j937), la consulta por lotes devuelve el módulo histórico `go.opentelemetry.io/otel/exporters/otlp/otlptrace` incluso en `v1.48.0`. Solo para esa combinación se contrasta el registro completo de OSV con GitHub Advisory Database. Ambos deben confirmar el límite histórico `< 1.3.0` y el intervalo revisado. El informe conserva el aviso en `findings` y documenta las fuentes en `outOfRange`. Ante datos ambiguos o errores de consulta se bloquea la verificación. Los avisos de los exportadores concretos se evalúan por separado.

`make tools` instala las herramientas verificadas en un directorio privado del proyecto. Las cachés se identifican por el manifiesto exacto, con comprobación nativa y de SHA-256; la aceptación requiere base de vulnerabilidades actualizada y comprobación OSV. Los scripts de operaciones no recurren a un Compose o Trivy global sin verificar. Una operación de lectura puede usar individualmente el binario verificado que necesita; la imposibilidad de escanear no autoriza eludir controles ni eliminar un dump conservado.

La política de versiones y compatibilidad vive en [desarrollo](development.md#política-de-versiones). PostgreSQL 17 y Redis 7.4 conservan sus formatos de datos y siguen bajo soporte; una actualización mayor exige validar compatibilidad y recuperación en un entorno aislado. Docker Engine y el sistema operativo real se mantienen por separado; los escaneos del repositorio no acreditan el estado del host. ShellCheck tiene checksum fijado, pero no se presenta la ausencia de inventario Go como prueba de seguridad de sus dependencias.

## Protección de main

- Integración exclusivamente mediante PR.
- El control GitHub Actions `quality` debe pasar.
- No se permite eludir las reglas configuradas, incluidos administradores; tampoco force-push ni eliminación de `main`.

Las reglas de aprobación y Code Owners se gestionan en GitHub. Revisar la política si se amplía el equipo. La revisión de código nunca se sustituye por el resultado de un analizador.

## Mantenimiento continuo

Dependabot revisa Composer, npm, GitHub Actions, bases de imágenes fijadas y la imagen remota de copias. Las etiquetas locales de Compose no son imágenes de registro. El [inventario Go](../.github/workflows/go-lock-inventory.yml) se ejecuta semanalmente (lunes, 06:45 UTC), manualmente o en PRs que cambien las rutas configuradas. Revisa los seis grafos de dependencias de fuentes externas mediante `go list -m -u`, sin editar los bloqueos ni ejecutar `go mod tidy` sobre directorios sin código fuente.

Los avisos de grafos resueltos se registran aparte de las dependencias realmente enlazadas; las actualizaciones disponibles son candidatas a una revisión de compatibilidad. Un aviso de un módulo no utilizado o de pruebas upstream no demuestra exposición del ejecutable. En cambio, un aviso en un módulo enlazado bloquea el CI. Los cambios de bloqueos Go requieren comprobar también los SHA-256 de los Dockerfiles y los inventarios esperados de binarios. No se eliminan requisitos para simular una actualización ni se relajan controles para integrar una dependencia.
