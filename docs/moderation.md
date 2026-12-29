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

Las denuncias conservan denunciante, objetivo, motivo, estado, personal moderador, marcas de tiempo y decisión de visibilidad.

## Superficies

Las fichas y las opiniones permiten denunciar desde la interfaz. La API ofrece [operaciones para registrar y resolver denuncias](api-contracts.md#community).

El listado administrativo requiere `ROLE_ADMIN` y está disponible en `/es/admin/denuncias` y `/gl/admin/denuncias`.
