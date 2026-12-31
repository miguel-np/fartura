# Composición de la portada

## Objetivo
La portada facilita encontrar una receta y explorar contenido publicado. Vincula la búsqueda, las secciones y las acciones a destinos reales del catálogo.

## Escritorio
- El titular y la introducción dan paso a la búsqueda. La primera receta reciente con portada aporta la fotografía y enlaza a su ficha. El bloque funciona también cuando el catálogo carece de portadas.
- A partir de 64 rem, cuando no hay fotografía, el texto y la búsqueda ocupan dos columnas. A 1440 × 812 se ve el primer título del catálogo sin desplazarse. Con fotografía se mantiene la composición destacada.
- El fondo claro conserva el contraste del texto introducido, del foco y de las sugerencias. El enlace a explorar queda en segundo plano.
- Las secciones de recetas siguen siendo módulos independientes; cada vista adapta la composición a su tarea.

## Móvil
- El titular puede envolver sin ensanchar el ancho de pantalla.
- El buscador ocupa el ancho disponible; las acciones se apilan con un área táctil mínima de 44px.
- La fotografía va después del buscador y reserva su proporción mientras carga.
- Las tarjetas reservan su proporción de imagen; un fallo de imagen no elimina el título ni la acción.
- La página sigue mostrando contenido y acciones sin JavaScript. `prefers-reduced-motion` elimina el movimiento no esencial de controles.

## Revisión

Usa la [matriz visual](visual-regression-matrix.md) para elegir anchos y estados. Las entradas a categorías deben enlazar a filtros que el catálogo admita.
