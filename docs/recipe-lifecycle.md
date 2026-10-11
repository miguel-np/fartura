# Ciclo de vida de las recetas

## Decisión de producto

El MVP ofrece retirada reversible mediante archivo y ocultación global mediante moderación. No ofrece eliminación física de recetas desde la interfaz de autor ni desde la API. La eliminación irreversible queda deliberadamente fuera de alcance hasta definir las obligaciones de conservación, privacidad, auditoría y denuncias.

## Estados y transiciones

### Borrador

El autor puede editarlo, publicarlo o archivarlo. No es público ni aparece en el sitemap.

### Publicada

La versión publicada y sus localizaciones visibles se sirven públicamente y aparecen en las consultas de descubrimiento y sitemap. El autor puede crear una versión nueva o archivar la receta completa.

### Archivada

La operación de archivo del agregado cambia todas sus versiones a `archived`. Se conserva el historial para no destruir datos editoriales ni romper relaciones comunitarias.

- Las páginas públicas dejan de encontrar una versión con estado `published` y responden 404.
- Las consultas que alimentan descubrimiento y sitemap dejan de incluirla.
- No se genera una redirección hacia una receta diferente.
- Las localizaciones, los slugs históricos, las opiniones, favoritos, elementos de colecciones, denuncias y datos de moderación se conservan.
- El archivo es idempotente: repetir la operación no borra más información ni cambia el resultado.

El autor propietario puede volver a publicar la última versión archivada mediante el flujo normal de publicación. La publicación valida de nuevo sus ingredientes y pasos y reutiliza el historial de slugs; no se crea una URL distinta solo por archivar y recuperar. Si esa versión no está completa, el autor debe editar y guardar una versión válida antes de publicarla.

### Ocultación por moderación

La moderación global es independiente del archivo editorial. Una receta oculta devuelve 404 y se excluye del sitemap aunque su versión siga marcada como publicada. Resolver la moderación puede restaurar su visibilidad, mientras que archivar una receta cambia el estado editorial y requiere una nueva publicación.

## Por qué no hay eliminación física

Un borrado directo de `recipe` activa algunas cascadas de base de datos, pero no define el tratamiento de todos los datos relacionados. `content_report` y `content_moderation` conservan el tipo e identificador del objetivo sin FK hacia la receta; las opiniones, colecciones, favoritos, medios y analítica tienen políticas de retención diferentes. Borrar solo la receta podría destruir evidencia o dejar referencias históricas incoherentes.

Antes de añadir eliminación irreversible hace falta una política específica que defina solicitudes de supresión, retención de denuncias/auditoría, limpieza o anonimización de relaciones, archivos multimedia, plazos, autorización administrativa y recuperación. Cuando se acuerde, deberá implementarse como caso de uso transaccional y auditado, no como un DELETE genérico desde un controlador.

## Consistencia SEO

El sitemap se genera bajo demanda con consultas ligeras de localizaciones y versiones publicadas. Al archivar, el cambio de estado de las versiones es suficiente para que las consultas de listado y recuento dejen de incluir la receta. La moderación se filtra expresamente en ambas consultas. No se mantiene una copia estática que haya que regenerar.

Una URL archivada responde 404 porque el retiro es reversible; no se envía 410 ni una redirección permanente que sugiera una baja definitiva. Al volver a publicar, la URL histórica vuelve a servir el contenido y las redirecciones de slugs se siguen gestionando por el historial ya existente.

## Validación

El ciclo debe mantenerse cubierto por pruebas unitarias de la transición del agregado y por pruebas funcionales que comprueben archivo, desaparición de la URL y del sitemap, y restauración mediante publicación. La política de moderación se comprueba por separado para asegurar que ambos mecanismos no se confunden.
