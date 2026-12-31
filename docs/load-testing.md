# Pruebas de carga y presupuestos de capacidad

## Alcance

Los scripts k6 de [`tests/load/`](../tests/load/) incluyen recorridos de lectura y una prueba de capacidad que escribe exclusivamente en la pila descartable de CI.

- `tests/load/public.js`: Home, búsqueda, autocomplete, ficha de receta y formulario de acceso.
- `tests/load/authenticated-read.js`: login real con CSRF y lecturas autenticadas de favoritos, colecciones, opiniones de una receta y una variante pública de imagen.
- `tests/load/capacity.js`: combina navegación pública, acceso de cuentas sintéticas, lectura y cambio de favoritos, publicación y lectura de opiniones, subida de imágenes y lectura de variantes.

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
export LOAD_TEST_RECIPE_ID='<uuid-de-la-misma-receta>'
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
- La suite que escribe requiere el origen HTTPS de loopback y las cuentas sintéticas de la pila `fartura-ci`. El trabajo de CI elimina los contenedores y volúmenes al terminar, incluso si falla la carga.
- Registra el entorno, el SHA, el resumen de k6 y el análisis de recursos en [#127](https://github.com/miguel-np/fartura/issues/127).

## Preservación de calidad del descubrimiento

La optimización del ranking no debe asumir que todas las versiones publicadas conservan ingredientes y pasos: los registros históricos o inconsistentes siguen siendo representables en PostgreSQL. Una prueba de integración verifica las señales de calidad reales. La comparación de consultas sobre 50.000 recetas sintéticas y 90.000 versiones (incluidos estados históricos, localizaciones y registros incompletos) descartó una simplificación que alteraba el conjunto de candidatos. Se mantiene la consulta de referencia porque las alternativas equivalentes no demostraron una mejora de rendimiento consistente y una de ellas degradaba el plan con memoria limitada. El índice de recuperación de medios se evalúa por separado.

## Carga de CI sobre la imagen de producción

El trabajo **Production image and smoke test** ejecuta [`run-ci.sh`](../tests/load/run-ci.sh) contra Caddy, PHP-FPM, PostgreSQL, Redis y Messenger. Caddy emite un certificado para localhost y el k6 nativo del artefacto verificado usa esa CA en un entorno limpio. La aplicación usa su adaptador S3 habitual con Moto en una red interna y un bucket en memoria. Cada ejecución crea sus propias cuentas, contraseña e imagen JPEG de 1600 × 1000. El primer envío genera y publica una portada real para las lecturas posteriores.

| Perfil | Cómo ejecutarlo | Catálogo | Concurrencia y duración por fase |
| --- | --- | --- | --- |
| Humo | Push a `main` o actualización de una PR | 10.000 recetas | 2 VU públicos, 2 lectores autenticados y 1 autor durante 150 s |
| Extendido | Programación semanal o **Actions → CI → Run workflow**, seleccionando la rama a verificar | 1.000 y 10.000 recetas, en fases consecutivas | 6 VU públicos, 8 lectores autenticados y 1 autor durante 300 s por tamaño |

Cada vuelta pública alterna fragmento corto, término selectivo, término frecuente y consulta sin coincidencias. El perfil de humo conserva la ventana anterior de 150 s, la pausa de 6 s por VU público y los mismos umbrales de latencia, y exige al menos 0,20 solicitudes/s por ruta pública. El resumen separa sus latencias y recuentos en búsqueda y autocompletado. El perfil extendido escalona el arranque de los 15 VU en los primeros 17,5 s y conserva sus pausas durante la fase para reproducir llegadas distribuidas. Comprueba además la recuperación tras reiniciar Redis y PostgreSQL. Luego detiene el worker, exige que queden en cola tres subidas aceptadas, lo arranca y verifica que las tres imágenes alcancen el estado listo y que un mensaje de prueba complete el recorrido hasta Redis. Un incumplimiento de latencia conserva el resultado fallido de CI y la ejecución continúa para medir ambos catálogos y la recuperación si la pila sigue operativa.

### Presupuestos del perfil extendido

| Flujo | p95 | p99 | Mínimo observado por fase |
| --- | ---: | ---: | ---: |
| Portada, ficha, formulario de acceso | < 1 s | < 2 s | 0,25 solicitudes/s por ruta |
| Búsqueda HTML | < 1,2 s | < 2,5 s | 0,25 solicitudes/s |
| Autocompletado | < 0,5 s | < 1 s | 0,25 solicitudes/s |
| Envío de acceso | < 1,5 s | < 3 s | 9 accesos al inicio de la fase |
| Lectura y cambio de favoritos | < 1 s | < 2 s | 0,12 solicitudes/s por operación |
| Lectura y publicación de opiniones | < 1,2 s | < 2,5 s | 0,12 solicitudes/s por operación |
| Lectura de variante pública | < 0,5 s | < 1 s | 0,02 solicitudes/s |
| Subida de imagen | < 1,5 s | < 3 s | 0,02 solicitudes/s |
| Obtención del token CSRF de medios | < 1 s | < 2 s | 0,02 solicitudes/s |

Cada fase exige menos de 1 % de fallos HTTP, más de 99 % de comprobaciones correctas por flujo y cero respuestas 429. Estos mínimos detectan regresiones del recorrido completo con la concurrencia programada. La búsqueda y el autocompletado comparten una cuota de 60 solicitudes/min por IP. Con seis VU y una pausa de 18 s, el perfil extendido ofrece alrededor de 40 solicitudes/min de búsqueda y autocompletado en conjunto. Ocho lectores con pausas de 55 s ofrecen unas 17 escrituras/min frente a la reposición de 20/min por IP. La única identidad editorial sube aproximadamente dos imágenes/min frente a una reposición de tres/min por cuenta. Antes de cada subida obtiene el token CSRF de la API de medios en la misma sesión, sin persistir ni registrar el token; la recuperación del worker usa el mismo cliente. Las cuotas permanecen activas durante toda la prueba.

### Interpretación de capacidad

Descarga el artefacto **production-load** del trabajo. Los archivos `catalog-*-k6.json` incluyen solicitudes/s, mediana, p95 y p99, volumen, fallos y 429. Compara los mismos grupos de consulta entre catálogos y revisa el tamaño de muestra. Los percentiles de login y de medios se basan en pocas solicitudes. `resources.txt` contiene muestras UTC de conexiones totales y activas de PostgreSQL, memoria y clientes de Redis, contadores HTTP, colas y CPU/memoria por contenedor, a intervalos aproximados de cinco segundos. `worker.txt` registra las imágenes procesadas y los percentiles hasta el estado listo, con resolución de un segundo. `recovery.txt` registra los tiempos de recuperación del perfil extendido.

| Recurso | Objetivo operativo inicial para el MVP |
| --- | --- |
| PostgreSQL | Mantener el pico de conexiones de cliente por debajo del 70 % de `max_connections`. Comparar activas con totales y revisar esperas si aumenta p95 con el catálogo. |
| Redis | Mantener el pico de memoria por debajo del 70 % de `maxmemory` cuando tenga límite, con cero expulsiones y sin crecimiento sostenido de clientes bloqueados. Si `maxmemory` es 0, usar el límite efectivo del contenedor o del host para evaluar margen. |
| Messenger | Terminar la fase con `async=0`, `failed=0` y todas las imágenes de carga listas. Investigar un backlog creciente y medir el tiempo de drenaje durante la recuperación. |
| CPU y memoria | Buscar margen de al menos 30 % frente a las cuotas efectivas de CPU y RAM de cada servicio. Contrastar los picos con p95/p99 y el backlog de la misma fase. |

El emulador S3, la única IP y el runner compartido delimitan la capacidad que se puede inferir en CI. Para aceptar un presupuesto de producción, repite el perfil en una pila descartable con recursos equivalentes a staging, bucket sintético propio y suficientes IP de origen para el tráfico previsto. Registra el SHA, tamaño de catálogo, mezcla de tráfico, cuotas, percentiles, throughput y qué recurso o cuota se alcanza primero. Los objetivos iniciales se revisan con esa medición.

En un ensayo con 1.000 recetas y los 15 VU arrancando a la vez, el acceso alcanzó 1,95 s p95 y el autocompletado 567 ms p95 y 1,56 s p99. Se completaron las 885 solicitudes sin fallos HTTP ni rechazos por cuota. PostgreSQL llegó a 4 de 100 conexiones y Messenger procesó las 10 imágenes, con un backlog observado de un mensaje. Este ensayo identifica el impacto de una ráfaga sincronizada en el acceso y el autocompletado. El perfil habitual distribuye las llegadas y conserva los mismos umbrales de latencia. [Ejecución del ensayo](https://github.com/miguel-np/fartura/actions/runs/52956639219).
