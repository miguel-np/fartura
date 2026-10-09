# Arquitectura y mantenimiento CSS

## Orden común de carga

`templates/base.html.twig` carga las hojas comunes en este orden:

1. `design-system.css`: tokens y aliases globales.
2. `app.css`: base histórica y layout de la aplicación.
3. `premium.css`: composición editorial y patrones de interacción.
4. El bloque `page_styles`, reservado a estilos de vistas operativas que deben preceder los overrides responsive.
5. `responsive.css`: ajustes transversales por viewport.
6. El bloque `head`, donde cada vista añade su hoja de componente si la necesita.

Solo las vistas administrativas cargan `backoffice.css` desde `page_styles`; solo las vistas de autenticación y cuenta cargan `auth.css` desde `head`. Así, Home, búsqueda y fichas públicas no transfieren CSS de autenticación ni de backoffice. La ubicación del bloque operativo conserva la precedencia de `responsive.css` sobre el CSS administrativo, y el CSS de autenticación conserva su precedencia de página después de las reglas comunes.

## Responsabilidad de cada capa

- Tokens, color, espaciado, radios, elevación, tipografía y movimiento pertenecen a `design-system.css`.
- `app.css` conserva la base existente y las reglas de compatibilidad mientras se migra gradualmente; no se debe reescribir el archivo histórico dentro de una issue cosmética.
- `premium.css` define composición de producto y debe consumir tokens existentes en vez de duplicar primitivas semánticamente equivalentes.
- `backoffice.css` y `auth.css` están acotadas a sus plantillas; `responsive.css` contiene invariantes transversales y no introduce una paleta paralela.

## Contratos automatizados

`scripts/check-css-contracts.js` verifica:

- orden de estilos comunes y ausencia de hojas de autenticación/backoffice en la plantilla base;
- carga de `auth.css` en las plantillas de cuenta/autenticación que la necesitan;
- carga de `backoffice.css` en las vistas administrativas;
- posición del bloque `page_styles` antes de `responsive.css`;
- resolución de todas las referencias `var(--token)`;
- existencia de contratos para tarjeta, encabezados, formulario, estado vacío, tabla y paginación.

Ejecutar con `npm run check:css-contracts`. El contrato no sustituye Stylelint, la inspección de especificidad, Playwright ni la revisión de capturas; tampoco detecta conflictos semánticos entre reglas válidas.

## Reglas para cambios nuevos

1. Preferir tokens y clases semánticas frente a selectores globales o profundamente anidados.
2. Evitar `!important`; si un override resulta imprescindible, documentar el motivo y limitar su alcance.
3. No definir tokens locales si el sistema ya cubre el mismo significado.
4. Implementar estados de foco, deshabilitado, pendiente, error y `prefers-reduced-motion` cuando proceda.
5. No alterar la cascada sin pruebas y capturas antes/después a 320, 375, 768, 1280 y 1440 CSS px.

## Alcance de esta migración

La carga CSS se ha acotado por ruta, pero no se ha reescrito la cascada histórica ni se afirma que la especificidad global haya disminuido. Las capturas reales y su revisión siguen pendientes para validar la apariencia tras el cambio.
