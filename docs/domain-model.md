# Modelo de dominio

## Recipe

Agregado principal con identidad, slug, estado, autor y versiones publicadas.

La autoría se identifica por el UUID estable de `User`. Los emails no forman parte de las referencias de dominio entre agregados.

## RecipeVersion

El enum `RecipeStatus` define `draft`, `review`, `scheduled`, `published` y `archived`. El flujo editorial documentado cubre el borrador y la publicación.

Una receta solo puede tener una versión `published` a la vez. Esta invariancia se protege tanto en el dominio como en PostgreSQL mediante un índice único parcial. Guardar y publicar una nueva versión en una única acción editorial comparte una transacción: si la publicación falla, tampoco se persiste el nuevo borrador. La publicación y el guardado comprueban las versiones almacenadas bajo un bloqueo de la receta, y un agregado desactualizado no puede descartar historial confirmado. La portada de una receta existente se modifica mediante una operación específica, con comprobación del autor y del medio listo bajo bloqueo, sin reescribir versiones. Una publicación no restaura una portada anterior.

## RecipeIngredient

Campos: ingrediente, cantidad, unidad, preparación, posición y opcionalidad.

## RecipeStep

Orden, instrucciones y opcionalmente duración, temperatura e imagen.

## Ingredient

Catálogo canónico con sinónimos, alérgenos, nutrientes y unidades compatibles.

## Localización

El modelo prepara español y gallego mediante traducciones separadas del contenido canónico. La entrada de traducciones usa texto tipado y listas ordenadas que coinciden con todos los ingredientes y pasos de la versión; las solicitudes inválidas no se convierten silenciosamente en texto ni persisten traducciones parciales. El formulario devuelve los campos válidos en sus posiciones originales para permitir su corrección.

El locale de la interfaz no restringe el catálogo público. Las consultas de homepage y búsqueda seleccionan como máximo una traducción publicada por receta, priorizando el locale de interfaz cuando existe y recurriendo a cualquier otro idioma publicado cuando no existe. La receta conserva su idioma de contenido y este se muestra en la interfaz.

Las URLs públicas canónicas y sus enlaces alternativos siguen siendo específicas del idioma de contenido; una consulta desde otra interfaz puede conservar el idioma de UI sin duplicar la receta ni cambiar su canonical. La vista pública exige una correspondencia exacta de ingredientes y pasos con la versión publicada; si los datos localizados no coinciden, no se renderiza una receta parcial. La presentación y los datos estructurados se construyen a partir de una vista localizada tipada.

## Integridad y lectura

Las relaciones críticas con usuarios se refuerzan con claves foráneas en PostgreSQL. Una clave foránea compuesta exige que la localización pertenezca a la misma receta que su versión y otra que una portada opcional pertenezca al autor de la receta. Eliminar una versión conserva el borrado en cascada de sus localizaciones; eliminar un medio retira únicamente la portada, sin modificar la autoría. La migración de estas restricciones aborta si detecta asociaciones incompatibles, sin corregirlas ni eliminarlas automáticamente. Las consultas de listados públicos deben usar proyecciones ligeras y paginadas; la reconstitución completa del agregado queda reservada a los casos de uso que la necesitan.

## Mutaciones editoriales compartidas

Los controladores HTML y JSON delegan creación del borrador, nueva versión, publicación principal, guardado y publicación de traducciones en `RecipeEditorialService`. Reciben `RecipeDraftInput` y `RecipeTranslationInput` tipados; el actor editorial representa la identidad autenticada y la capacidad de gestionar el catálogo resuelta por el adaptador HTTP. El servicio verifica que el actor sea propietario o editor del catálogo antes de mutar una receta existente. La eliminación continúa reservada al propietario.

El servicio comprueba la revisión esperada y delega la persistencia a los repositorios transaccionales: no reproduce SQL ni decide respuestas HTTP. Los adaptadores conservan CSRF, permisos de ruta, validación de formularios, requisitos de perfil y errores localizados existentes, además de la presentación y preservación de datos ante conflictos. No se altera la política de autorización ni de perfil de una ruta para uniformar su respuesta. Las fábricas conservan sus entradas anteriores y delegan a los contratos tipados.

## Opiniones y valoraciones

`recipe.comments_enabled` es una opción independiente de las versiones del contenido (activa por defecto). `recipe_review` conserva el comentario y su moderación; el campo `rating` histórico puede ser nulo en comentarios independientes. `recipe_rating` tiene clave primaria `(user_id, recipe_id)`, puntuación 1–5 y fechas de creación y modificación. El cambio de puntuación es un upsert único; las operaciones combinadas legadas conservan atomicidad. La migración `Version20261231102000` retiene los datos de opiniones y votos históricos, no debe revertirse destructivamente: para volver a un esquema anterior debe usarse una copia de seguridad verificada y evaluarse la preservación de votos posteriores.
