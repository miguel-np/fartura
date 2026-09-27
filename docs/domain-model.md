# Modelo de dominio

## Recipe

Agregado principal con identidad, slug, estado, autor y versiones publicadas.

La autoría se identifica por el UUID estable de `User`. Los emails no forman parte de las referencias de dominio entre agregados.

## RecipeVersion

Estados previstos: draft, review, scheduled, published, archived.

Una receta solo puede tener una versión `published` a la vez. Esta invariancia se protege tanto en el dominio como en PostgreSQL mediante un índice único parcial.

## RecipeIngredient

Campos: ingrediente, cantidad, unidad, preparación, posición y opcionalidad.

## RecipeStep

Orden, instrucciones y opcionalmente duración, temperatura e imagen.

## Ingredient

Catálogo canónico con sinónimos, alérgenos, nutrientes y unidades compatibles.

## Localización

El modelo prepara español y gallego mediante traducciones separadas del contenido canónico.

## Integridad y lectura

Las relaciones críticas con usuarios se refuerzan con claves foráneas en PostgreSQL. Las consultas de listados públicos deben usar proyecciones ligeras y paginadas; la reconstitución completa del agregado queda reservada a los casos de uso que la necesitan.
