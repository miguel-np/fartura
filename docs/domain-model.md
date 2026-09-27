# Modelo de dominio

## Recipe

Agregado principal con identidad, slug, estado, autor, versión publicada y metadatos gastronómicos/SEO.

## RecipeVersion

Estados previstos: draft, review, scheduled, published, archived.

## RecipeIngredient

Campos: ingrediente, cantidad, unidad, preparación, posición y opcionalidad.

## RecipeStep

Orden, instrucciones y opcionalmente duración, temperatura e imagen.

## Ingredient

Catálogo canónico con sinónimos, alérgenos, nutrientes y unidades compatibles.

## Localización

El modelo prepara español y gallego mediante traducciones separadas del contenido canónico.

## Integridad

No se permiten cantidades negativas, relaciones inexistentes, slugs duplicados donde no proceda ni posiciones incompatibles.
