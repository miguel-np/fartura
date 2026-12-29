# Moderación global

Fartura distingue entre la moderación local de opiniones por el propietario de una receta y la intervención global de plataforma.

## Denuncias

Los usuarios autenticados pueden denunciar recetas, opiniones, usuarios o imágenes. Un mismo usuario solo puede registrar una denuncia para el mismo objetivo gracias a una restricción única en PostgreSQL.

Los motivos actuales son:

- spam;
- abuso o acoso;
- contenido ofensivo;
- suplantación;
- contenido ilegal;
- publicidad no permitida;
- otro.

El flujo pasa de `reported` a `reviewing`, `resolved` o `rejected`.

La resolución `resolved` aplica la política global de ocultación. La resolución `rejected` cierra la denuncia. Los estados de visibilidad global y de la opinión se gestionan por separado.

Las decisiones sobre denuncias del mismo objetivo se serializan dentro de una transacción. Rechazar una denuncia no vuelve a mostrar un objetivo si queda otra denuncia resuelta; en ese caso se mantiene el motivo y el moderador de la ocultación efectiva. Al rechazar la última denuncia resuelta se restablece la visibilidad según la política existente. El estado de la denuncia, la visibilidad y su historial se registran de forma atómica.

Las denuncias conservan denunciante, objetivo, motivo, estado, personal moderador, marcas de tiempo y decisión de visibilidad.

## Superficies

Las fichas y las opiniones permiten denunciar desde la interfaz. La API ofrece [operaciones para registrar y resolver denuncias](api-contracts.md#community).

El listado administrativo requiere `ROLE_ADMIN` y está disponible en `/es/admin/denuncias` y `/gl/admin/denuncias`. Los recuentos del panel abarcan todas las opiniones pendientes y denuncias abiertas. Las colas muestran hasta 100 resultados en orden estable y aplican la búsqueda, valoración y estado antes del límite; su contador total representa todos los registros disponibles en la cola, no solo el primer bloque.
