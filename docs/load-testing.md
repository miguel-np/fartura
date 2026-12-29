# Pruebas de carga y presupuestos de capacidad

## Alcance

Los scripts k6 de [`tests/load/`](../tests/load/) son una primera suite reproducible y de solo lectura. No hacen publicaciones, no cambian favoritos, no suben imágenes y no deben apuntar a producción por defecto.

- `tests/load/public.js`: Home, búsqueda, autocomplete, ficha de receta y formulario de acceso.
- `tests/load/authenticated-read.js`: login real con CSRF y lecturas autenticadas de favoritos, colecciones, opiniones de una receta y una variante pública de imagen.

Cada VU del escenario autenticado requiere una cuenta de prueba propia. Usa recetas e imágenes creadas para el entorno de prueba; nunca cuentas ni datos personales de usuarios reales.

## Requisitos

Instala k6 desde el repositorio oficial del sistema operativo. La aplicación objetivo tiene que estar en ejecución y lista, con fixtures y credenciales de carga. No uses URLs con tokens, datos personales ni secretos dentro de las rutas.

## Carga de lectura pública

Para desarrollo local, sustituye el slug por una receta publicada del entorno local:

```sh
export BASE_URL=http://127.0.0.1:8000
export LOAD_TARGET_ENV=local
export LOAD_TEST_RECIPE_PATH='/es/recetas/<slug-publicado-de-prueba>'
export LOAD_VUS=5
k6 run --summary-export=load-public-summary.json tests/load/public.js
```

La suite aborta si `/health/ready` no responde 200. La carga pública parte de 1 VU, sube aproximadamente hasta la mitad del pico en 30 segundos, alcanza el pico durante los 60 segundos siguientes y baja a cero en 30 segundos. El máximo permitido por el script es 50 VU para evitar incrementos accidentales excesivos.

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
k6 run --summary-export=load-authenticated-summary.json tests/load/authenticated-read.js
```

Configura valores solo en el terminal/secret store del entorno, nunca en el repositorio ni en informes. Usa al menos tantos usuarios como VU configurados, porque cada VU mantiene una sesión propia.

## Umbrales de partida

Los scripts aplican presupuestos iniciales de laboratorio. Exigen menos del 1 % de respuestas HTTP fallidas y más del 99 % de comprobaciones correctas.

| Flujo | p95 | p99 |
| --- | ---: | ---: |
| Portada, ficha, formulario público de acceso, favoritos y colecciones | < 1 s | < 2 s |
| Búsqueda y opiniones de una receta | < 1,2 s | < 2,5 s |
| Autocompletado y lectura de una imagen | < 0,5 s | < 1 s |
| Envío del formulario de acceso | < 1,5 s | < 3 s |

Revisa estos umbrales después de medir una línea base en un entorno representativo.

El resumen de k6 proporciona throughput, contadores de errores y latencias avg/mediana/p90/p95/p99. Durante la misma ventana, recoge por separado los datos de Prometheus `/metrics` y del host: conexiones activas/máximas de PostgreSQL, uso/latencia de Redis, backlog de las colas `async`/`failed`, CPU y memoria de app/worker/database. Correlaciona los puntos temporales con el resumen de k6; el script cliente no puede inferir esos recursos de servidor por sí solo.

## Seguridad y límites actuales

- El target local se limita a loopback. Los targets remotos deben declarar `LOAD_TARGET_ENV=development` o `staging`.
- Para un target declarado `production`, además se exige `CONFIRM_PRODUCTION_LOAD=YES`. Esto es una segunda barrera técnica, no una autorización: hace falta aprobar ventana, nivel de carga, rollback y propietario del servicio antes de lanzar nada contra producción.
- La suite solo lee los flujos cubiertos. Publicación de opiniones, escritura de favoritos, subida de imágenes, generación de variantes y medición de backlog de Messenger necesitan escenarios mutantes separados, fixtures descartables, limpieza y observación de colas.
- Registra el entorno, el SHA, el resumen de k6 y el análisis de recursos en [#127](https://github.com/miguel-np/fartura/issues/127).

## Caché de portada y recetas relacionadas

La aplicación reutiliza las tarjetas públicas en Redis mediante `cache.app` durante 30 segundos. Cada idioma tiene entradas independientes para portada y relacionadas. Las relacionadas comparten las cuatro primeras candidatas y excluyen la receta actual antes de entregar tres. Los favoritos pueden tardar hasta 30 segundos en cambiar el orden. La selección de favoritos del usuario sigue siendo individual.

Aplica la migración `Version20261229143000` antes de activar el código. Los cambios en recetas, versiones, traducciones, slugs, opiniones y moderación actualizan la revisión en la misma transacción de PostgreSQL. Cada conexión escribe en una de 64 filas para repartir los bloqueos. Las lecturas dentro de una transacción omiten Redis. Para revertir, vuelve primero al código anterior y después revierte la migración.

En staging, compara la primera petición tras publicar con las siguientes en ambos idiomas. Mide p95 y p99 de portada y ficha, las esperas por bloqueo al publicar y la tasa de aciertos de caché. Comprueba que ocultar una receta o una opinión actualiza la siguiente lectura y que una transacción revertida conserva el resultado anterior.

## Búsqueda por fragmentos

La migración `Version20261229151000` requiere que PostgreSQL disponga de `pg_trgm` y que la extensión esté instalada o el usuario de migraciones pueda crearla. Crea dos índices GIN parciales y estadísticas sobre títulos y descripciones. La creación bloquea escrituras en `recipe_localization` durante la migración. La reversión conserva la extensión compartida.

En las mediciones de búsqueda y autocompletado incluye términos específicos, palabras muy frecuentes, fragmentos de uno y dos caracteres y consultas sin resultados. Mide cada grupo por separado. PostgreSQL puede elegir un recorrido secuencial para fragmentos muy cortos o frecuentes. Comprueba también el coste de publicación de traducciones con los índices activos.
