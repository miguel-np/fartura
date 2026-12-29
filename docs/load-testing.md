# Pruebas de carga y presupuestos de capacidad

## Alcance

Los scripts k6 de [`tests/load/`](../tests/load/) son una primera suite reproducible y de solo lectura. No hacen publicaciones, no cambian favoritos, no suben imágenes y no deben apuntar a producción por defecto.

- `tests/load/public.js`: Home, búsqueda, autocomplete, ficha de receta y formulario de acceso.
- `tests/load/authenticated-read.js`: login real con CSRF y lecturas autenticadas de favoritos, colecciones, opiniones de una receta y una variante pública de imagen.

Cada VU del escenario autenticado requiere una cuenta de prueba propia. Usa recetas e imágenes creadas para el entorno de prueba; nunca cuentas ni datos personales de usuarios reales.

## Requisitos

En Linux, `make tools` prepara el k6 nativo de fuentes y dependencias bloqueadas, con verificación de SHA-256, Trivy y OSV. Usa el comando `sh scripts/run_hardened_tool.sh k6` para ejecutar ese binario aprobado. La aplicación objetivo tiene que estar en ejecución y lista, con fixtures y credenciales de carga. No uses URLs con tokens, datos personales ni secretos dentro de las rutas.

## Carga de lectura pública

Para desarrollo local, sustituye el slug por una receta publicada del entorno local:

```sh
export BASE_URL=http://127.0.0.1:8000
export LOAD_TARGET_ENV=local
export LOAD_TEST_RECIPE_PATH='/es/recetas/<slug-publicado-de-prueba>'
export LOAD_VUS=2
export LOAD_THINK_SECONDS=6
sh scripts/run_hardened_tool.sh k6 run --no-usage-report --summary-export=load-public-summary.json tests/load/public.js
```

La suite aborta si `/health/ready` no responde 200. La carga pública parte de 1 VU, sube aproximadamente hasta la mitad del pico en 30 segundos, alcanza el pico en otros 30 segundos y lo mantiene durante 60 segundos antes de bajar a cero. El máximo permitido por el script es 50 VU para evitar incrementos accidentales excesivos.

## Carga autenticada de solo lectura

Prepara al menos una cuenta dedicada por VU, con la misma contraseña de test, y una receta publicada con una variante de imagen disponible:

```sh
export BASE_URL=https://fartura-staging.example.invalid
export LOAD_TARGET_ENV=staging
export LOAD_TEST_USERS=load-user-01@example.test,load-user-02@example.test,load-user-03@example.test
export LOAD_TEST_PASSWORD='<contraseña-del-entorno-de-test>'
export LOAD_TEST_RECIPE_PATH='/es/recetas/<slug-publicado-de-prueba>'
export LOAD_TEST_MEDIA_PATH='/media/recipes/<id-prueba>/cover/thumb.webp'
export LOAD_VUS=3
sh scripts/run_hardened_tool.sh k6 run --no-usage-report --summary-export=load-authenticated-summary.json tests/load/authenticated-read.js
```

Configura valores solo en el terminal/secret store del entorno, nunca en el repositorio ni en informes. Usa al menos tantos usuarios como VU configurados, porque cada VU mantiene una sesión propia.

El escenario conserva la cookie de sesión durante todas las iteraciones de cada VU. Las lecturas de favoritos y colecciones fallan si devuelven una redirección al acceso.

## Umbrales de partida

Los scripts aplican presupuestos iniciales de laboratorio. Exigen menos del 1 % de respuestas HTTP fallidas y más del 99 % de comprobaciones correctas.

| Flujo | p95 | p99 |
| --- | ---: | ---: |
| Portada, ficha, formulario público de acceso, favoritos y colecciones | < 1 s | < 2 s |
| Búsqueda y opiniones de una receta | < 1,2 s | < 2,5 s |
| Autocompletado y lectura de una imagen | < 0,5 s | < 1 s |
| Envío del formulario de acceso | < 1,5 s | < 3 s |

Revisa estos umbrales después de medir una línea base en un entorno representativo.

Registra los HTTP 429 por separado al interpretar una prueba. La búsqueda y las imágenes tienen límites propios por IP y los VU lanzados desde un solo generador comparten esa cuota. Una ejecución que alcance el límite mide también el rechazo de peticiones y sus percentiles deben interpretarse con esa condición.

El resumen de k6 proporciona throughput, contadores de errores y latencias avg/mediana/p90/p95/p99. Durante la misma ventana, recoge por separado los datos de Prometheus `/metrics` y del host: conexiones activas/máximas de PostgreSQL, uso/latencia de Redis, backlog de las colas `async`/`failed`, CPU y memoria de app/worker/database. Correlaciona los puntos temporales con el resumen de k6; el script cliente no puede inferir esos recursos de servidor por sí solo.

## Caché de portada y recetas relacionadas

La aplicación reutiliza las tarjetas públicas en Redis mediante `cache.app` durante 30 segundos. Cada idioma tiene entradas independientes para portada y relacionadas. Las relacionadas comparten las cuatro primeras candidatas y excluyen la receta actual antes de entregar tres. Los favoritos pueden tardar hasta 30 segundos en cambiar el orden. La selección de favoritos del usuario sigue siendo individual.

Aplica la migración `Version20261229143000` antes de activar el código. Los cambios en recetas, versiones, ingredientes, pasos, traducciones, slugs, opiniones y moderación actualizan la revisión en la misma transacción de PostgreSQL. Cada conexión escribe en una de 64 filas para repartir los bloqueos. Las lecturas dentro de una transacción omiten Redis. Para revertir, vuelve primero al código anterior y después revierte la migración.

En staging, compara la primera petición tras publicar con las siguientes en ambos idiomas. Mide p95 y p99 de portada y ficha, las esperas por bloqueo al publicar y la tasa de aciertos de caché. Comprueba que ocultar una receta o una opinión actualiza la siguiente lectura y que una transacción revertida conserva el resultado anterior.

## Búsqueda por fragmentos

La migración `Version20261229151000` requiere que PostgreSQL disponga de `pg_trgm` y que la extensión esté instalada o el usuario de migraciones pueda crearla. Crea dos índices GIN parciales y estadísticas sobre títulos y descripciones. La creación bloquea escrituras en `recipe_localization` durante la migración. La reversión conserva la extensión compartida.

En las mediciones de búsqueda y autocompletado incluye términos específicos, palabras muy frecuentes, fragmentos de uno y dos caracteres y consultas sin resultados. Mide cada grupo por separado. PostgreSQL puede elegir un recorrido secuencial para fragmentos muy cortos o frecuentes. Comprueba también el coste de publicación de traducciones con los índices activos.

## Seguridad y límites actuales

- El target local se limita a loopback. Los targets remotos deben declarar `LOAD_TARGET_ENV=development` o `staging`.
- Para un target declarado `production`, además se exige `CONFIRM_PRODUCTION_LOAD=YES`. Esto es una segunda barrera técnica, no una autorización: hace falta aprobar ventana, nivel de carga, rollback y propietario del servicio antes de lanzar nada contra producción.
- La suite solo lee los flujos cubiertos. Publicación de opiniones, escritura de favoritos, subida de imágenes, generación de variantes y medición de backlog de Messenger necesitan escenarios mutantes separados, fixtures descartables, limpieza y observación de colas.
- Registra el entorno, el SHA, el resumen de k6 y el análisis de recursos en [#127](https://github.com/miguel-np/fartura/issues/127).

## Preservación de calidad del descubrimiento

La optimización del ranking no debe asumir que todas las versiones publicadas conservan ingredientes y pasos: los registros históricos o inconsistentes siguen siendo representables en PostgreSQL. Una prueba de integración verifica las señales de calidad reales. La comparación de consultas sobre 50.000 recetas sintéticas y 90.000 versiones (incluidos estados históricos, localizaciones y registros incompletos) descartó una simplificación que alteraba el conjunto de candidatos. Se mantiene la consulta de referencia porque las alternativas equivalentes no demostraron una mejora de rendimiento consistente y una de ellas degradaba el plan con memoria limitada. El índice de recuperación de medios se evalúa por separado.

## Carga de CI sobre la imagen de producción

El trabajo de producción de GitHub Actions carga 10.000 recetas sintéticas en su base descartable. Ejecuta las rutas públicas por Caddy y PHP-FPM con Redis, PostgreSQL y el worker de Messenger activos. Usa dos usuarios virtuales y una pausa de seis segundos por vuelta para respetar el límite de búsqueda desde una IP. Exige respuestas directas de las rutas y aplica los presupuestos p95 y p99 de la suite.

El job ejecuta el binario nativo k6 del artefacto verificado de ese intento (sin imagen k6 externa ni contenedor con red del host); utiliza entorno limpio, desactiva telemetría y no hereda variables del runner. La prueba apunta exclusivamente al origen loopback de la pila descartable.

El artefacto `production-load` guarda el resumen k6 y muestras fechadas de CPU y memoria, conexiones de PostgreSQL, memoria de Redis y profundidad de las colas. En las ejecuciones semanales y manuales se amplía la fase de carga a cinco minutos. Después se reinician Redis, PostgreSQL y el worker uno a uno en el entorno descartable. Tras cada reinicio se comprueba readiness y se envía un mensaje al worker cuyo resultado se lee desde Redis.

En la suite pública se puede ajustar la pausa con `LOAD_THINK_SECONDS` y la duración de la fase de carga con `LOAD_HOLD_SECONDS`. La duración admite entre 60 y 1.800 segundos. Ajusta la pausa y el número de usuarios virtuales a las cuotas por IP del entorno. Evalúa el tráfico representativo y los fallos durante saturación por separado en staging.
