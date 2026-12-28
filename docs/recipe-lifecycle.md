# Ciclo de vida público de las recetas

## Decisión del MVP

La acción disponible para retirar una receta es el **borrado lógico**. No se elimina físicamente la fila de `recipe` ni se destruyen sus versiones, localizaciones, historial de slugs o relaciones comunitarias. El instante de retirada queda registrado en `deleted_at`.

No existe una función de restauración disponible para el autor en la interfaz actual. La restauración operativa, si fuese necesaria, requiere un procedimiento explícito y auditado; no se debe quitar `deleted_at` directamente desde la UI ni asumir que las referencias públicas vuelven a estar vigentes automáticamente.

## Efectos de retirar una receta

- Las páginas públicas resuelven como 404.
- La receta deja de aparecer en el sitemap y en los recuentos que calculan sus segmentos.
- No aparece en búsqueda, descubrimiento de portada, colecciones ni favoritos.
- Se conserva el historial de versiones, localizaciones, aliases, opiniones, favoritos, elementos de colecciones y registros de denuncia/moderación.
- El slug eliminado continúa reservado para evitar que una URL histórica se asigne por accidente a otra receta.

La ocultación por moderación es independiente del borrado lógico: una receta moderada puede continuar existiendo en el sistema editorial, pero no debe aparecer en superficies públicas. El borrado lógico impide resolver la receta incluso cuando no haya una marca de moderación.

## Borrado físico y retención

El borrado físico no está expuesto en la UI ni en la API del MVP. Las tablas de denuncia y moderación conservan identificadores de objetivo sin una relación FK directa con la receta; eliminar filas indiscriminadamente podría destruir la trazabilidad de decisiones de moderación o dejar referencias sin contexto.

Antes de añadir purga física deben definirse las obligaciones de privacidad y conservación, las relaciones que se anonimizan o eliminan, el tratamiento de medios, la auditoría, los plazos de retención y quién puede autorizar la operación. Debe ser un caso de uso separado, transaccional y auditable, no un `DELETE` genérico desde un controlador.

## Criterios SEO y consistencia

La retirada lógica se refleja en consultas SQL de lectura mediante `deleted_at IS NULL`; los listados y el recuento del sitemap deben usar el mismo criterio. La API de slug conserva las reservas históricas para no reutilizar una URL. No se redirige una receta eliminada a otra receta no equivalente y no se devuelve `410 Gone`, porque la plataforma conserva el registro internamente y la URL no es una baja definitiva irreversible.

Hay pruebas funcionales para el 404 y la exclusión de recetas retiradas del sitemap, búsqueda, portada y listados de comunidad. El seguimiento de la ejecución automatizada está en [#246](https://github.com/miguel-np/fartura/issues/246). La [consolidación de reglas de visibilidad](https://github.com/miguel-np/fartura/issues/287) cubre también publicación, slugs y moderación.
