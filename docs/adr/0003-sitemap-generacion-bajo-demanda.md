# ADR 0003: generación del sitemap bajo demanda

- **Estado:** aceptada
- **Fecha:** 2026-10-11

## Contexto

El sitemap de Fartura se genera dinámicamente. El índice cuenta las localizaciones públicas por idioma y enumera los segmentos; cada segmento ejecuta una consulta SQL paginada para obtener las URLs de recetas publicadas. El límite actual es de 50.000 URLs por archivo, incluyendo la página de inicio en el primer segmento. Las consultas excluyen recetas eliminadas lógicamente y contenido oculto por moderación.

Cada segmento puede cambiar tras publicar, eliminar o moderar una receta. Aún no hay métricas de producción que demuestren que estas consultas superen el presupuesto de latencia o carga de base de datos.

## Decisión

Mantener generación dinámica y síncrona. No añadir ahora una caché de aplicación, XML estático ni generación asíncrona.

La decisión se apoya en cuatro razones:

- Las operaciones son consultas de lectura limitadas por segmento y usan una proyección SQL ligera, sin reconstruir agregados completos.
- El recuento completo solo es necesario para enumerar segmentos en el índice. Las peticiones a cada segmento consultan la página directamente y no repiten el recuento.
- No hay volumen de catálogo ni patrón de tráfico medido que justifique añadir otra capa de infraestructura.
- La salida dinámica refleja los cambios de visibilidad sin introducir invalidación de caché ni un retraso de regeneración.

## Límites conocidos

- El índice ejecuta un recuento por idioma.
- El uso de `OFFSET` puede encarecer los segmentos muy alejados del principio a medida que aumenta el catálogo.
- El índice combinado de español y gallego solo puede enumerar hasta 50.000 archivos de sitemap. El endpoint rechaza con 503 un índice que exceda el límite, en lugar de emitir XML inválido; debe diseñarse una estrategia de publicación de índices antes de alcanzar esa capacidad.
- La paginación actual limita el número de URLs por archivo, pero el tamaño en bytes también debe monitorizarse para mantener los ficheros dentro de los límites de los buscadores.
- La generación dinámica no garantiza latencia baja para catálogos de cualquier tamaño sin medirlo.

## Criterios para revisar la decisión

Instrumentar tiempo de respuesta p50/p95/p99, duración de las consultas, filas leídas/devueltas, tamaño del XML y número de peticiones por segmento. Revisar planes con `EXPLAIN (ANALYZE, BUFFERS)` en un entorno representativo; no ejecutar carga no planificada contra producción.

Si se observa un cuello de botella, el orden de actuación será:

1. Optimizar la consulta e índices según los planes reales; valorar paginación por clave si `OFFSET` es material.
2. Evaluar caché HTTP o compartida con TTL acotado y una estrategia explícita de invalidación para publicaciones, borrado lógico, cambios de slug y moderación.
3. Considerar generación asíncrona únicamente si las consultas optimizadas siguen excediendo el presupuesto de latencia/carga. La publicación de segmentos generados deberá ser atómica y no sustituir una versión válida por un artefacto incompleto.

## Consecuencias

La opción actual minimiza la complejidad y mantiene el sitemap coherente con la visibilidad pública. No es una afirmación de escalabilidad ilimitada: es una decisión provisional que se revisará con datos de producción.
