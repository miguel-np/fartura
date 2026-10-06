# Moderación global

Fartura distingue entre la moderación local de opiniones por el propietario de una receta y la intervención global de plataforma.

## Denuncias

Los usuarios autenticados pueden denunciar recetas, opiniones, usuarios o media. Un mismo usuario sólo puede registrar una denuncia para el mismo objetivo gracias a una restricción única en PostgreSQL.

Los motivos actuales son:

- spam;
- abuso o acoso;
- contenido ofensivo;
- suplantación;
- contenido ilegal;
- publicidad no permitida;
- otro.

El flujo es:

reportado -> en revisión -> resuelto | rechazado

"resuelto" aplica la política global de ocultar el contenido. "rechazado" mantiene el contenido visible. El estado de la opinión original no se modifica: la visibilidad global es una capa independiente.

Los reportes conservan denunciante, objetivo, motivo, estado, operador de moderación, timestamps y decisión de visibilidad.

## Superficies

La denuncia HTML está disponible en el contexto de receta y opinión. La API permite registrar cualquier objetivo soportado:

- POST /api/community/reports
- POST /api/admin/reports/{reportId}

El listado administrativo está protegido con ROLE_ADMIN en /es/admin/denuncias y /gl/admin/denuncias.

La resolución distingue tres estados: reviewing, resolved y rejected.
