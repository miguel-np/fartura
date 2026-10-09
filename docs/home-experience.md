# Composición de Home

## Objetivo
La portada orienta primero a encontrar una receta y después a explorar contenido publicado. El hero no crea taxonomías ni resultados artificiales: búsqueda, secciones y acciones enlazan con rutas/capacidades que ya existen.

## Desktop
- La jerarquía del hero se limita a eyebrow, titular, introducción, búsqueda y CTA.
- El contenido se agrupa en un ancho legible y alinea la búsqueda y las acciones con el titular.
- La imagen de fondo mantiene un overlay para legibilidad y un fondo de color como fallback.
- Las secciones de recetas siguen siendo módulos independientes; Home no impone su composición al resto de rutas.

## Móvil
- El titular puede envolver sin ensanchar el viewport.
- El buscador ocupa el ancho disponible; los CTA se apilan con un área táctil mínima de 44px.
- Las tarjetas reservan su proporción de imagen; un fallo de media no elimina el título ni la acción.
- La página sigue mostrando contenido y acciones sin JavaScript. Reduced motion elimina el movimiento no esencial de controles.

## Revisión
Usar `docs/visual-regression-matrix.md` para la matriz de viewports y estados. La aprobación visual depende de capturas reales a 320/375/768/1280/1440px; la definición de este layout no sustituye esas capturas. No añadir chips de categorías hasta que el modelo de dominio exponga categorías reales y se puedan enlazar a filtros válidos.
