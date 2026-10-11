# ADR 0003: generación del sitemap bajo demanda

- **Estado:** aceptada
- **Fecha:** 2026-10-11

## Contexto

El sitemap de Fartura se genera dinámicamente. El índice calcula cuántos segmentos necesita cada idioma; cada segmento lee localizaciones correspondientes a versiones publicadas y devuelve como máximo 50.000 URLs. La paginación limita el trabajo por petición. La consulta usa una proyección SQL en vez de reconstituir todos los agregados de receta. La visibilidad de moderación se filtra en el listado y en el recuento.

Los segmentos pueden cambiar tras publicar, archivar, restaurar o moderar una receta. No se dispone de métricas de producción que demuestren que estas consultas superen el presupuesto de latencia o carga de base de datos.

## Decisión

Mantener la generación síncrona y dinámica. No añadir todavía caché de aplicación, generación estática ni procesamiento asíncrono.

Motivos:

- El volumen real de recetas y la frecuencia de rastreo todavía no justifican otra capa de infraestructura.
- La respuesta usa consultas de lectura limitadas por segmento y aprovecha índices existentes para slugs y moderación.
- La frescura del sitemap tras archivar o esconder contenido es más sencilla sin invalidación de caché.
- Un proceso asíncrono introduce estados adicionales: regeneración fallida, artefactos parciales, publicación atómica de segmentos y retraso entre un cambio editorial y la salida que consume el buscador.
- La caché no reduce necesariamente el coste si cada petición sigue calculando la clave y consultando el recuento; requiere invalidarse en todas las transiciones que cambian la visibilidad pública.

Esta decisión es provisional y se puede revisar con evidencia.

## Límites conocidos

- El índice ejecuta un recuento por idioma para enumerar los segmentos existentes.
- Las peticiones de segmento no repiten ese recuento: consultan directamente la página solicitada y devuelven 404 si un segmento posterior al primero no contiene resultados.
- La paginación mediante `OFFSET` puede degradarse en los segmentos muy alejados del principio a medida que crece el catálogo.
- Los segmentos se limitan a 50.000 URLs; la estrategia también debe respetar el límite de tamaño XML admitido por los buscadores.
- La generación dinámica no garantiza que cualquier catálogo futuro mantenga latencia baja sin medirlo.

## Cómo decidir una optimización

Primero instrumentar tiempo total, duración de consultas, filas devueltas, tamaño de XML, número de peticiones por segmento e impacto de estas consultas en la base de datos. Revisar los planes reales con `EXPLAIN (ANALYZE, BUFFERS)` en un entorno representativo, sin ejecutar pruebas de carga contra producción sin planificación.

Si las métricas muestran un cuello de botella:

1. Optimizar consultas e índices según los planes observados; valorar paginación por clave si el coste de `OFFSET` resulta material.
2. Evaluar caché HTTP o compartida con TTL acotado y una estrategia explícita de invalidación al publicar, archivar, restaurar, modificar slugs o cambiar moderación.
3. Introducir generación asíncrona solamente si generar segmentos bajo demanda supera el presupuesto de latencia o carga incluso después de optimizar las consultas. La publicación de artefactos deberá ser atómica y fallar de forma segura, sin reemplazar una versión válida por una incompleta.

## Consecuencias

La implementación actual es la alternativa más simple y coherente para la fase temprana del producto, no una garantía de escalabilidad ilimitada. La decisión de añadir caché o generación asíncrona se basará en métricas y no en una previsión de volumen sin datos.
