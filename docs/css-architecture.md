# Arquitectura y mantenimiento CSS

## Orden actual

`templates/base.html.twig` carga estas hojas en un orden deliberado:

1. `design-system.css`: tokens y aliases globales.
2. `app.css`: base histórica y layout de la aplicación.
3. `premium.css`: composición editorial y patrones de interacción.
4. `backoffice.css`: componentes de operaciones.
5. `responsive.css`: ajustes transversales por viewport.
6. `auth.css`: superficies de identidad y cuenta.

Este orden refleja la cascada real. No debe alterarse ni eliminarse una hoja sin revisar las dependencias visuales y ejecutar la matriz de regresión. La carga global de estilos específicos de backoffice/auth es una deuda de alcance de CSS que puede separarse cuando las plantillas/layouts y sus pruebas permitan verificar rutas, pero no se hace aquí a ciegas.

## Responsabilidad de cada capa

- Tokens, color, spacing, radios, elevación, tipografía y motion pertenecen a `design-system.css`.
- `app.css` conserva la base existente y las reglas de compatibilidad mientras se migra gradualmente; no se debe reescribir todo el archivo minificado dentro de una issue cosmética.
- `premium.css` puede definir composición de producto, pero debe consumir tokens existentes y evitar duplicar una primitiva con semántica equivalente.
- `backoffice.css`, `responsive.css` y `auth.css` deben mantener el alcance de sus componentes; los ajustes responsive no deben introducir una paleta/escala paralela.

## Contratos

`scripts/check-css-contracts.js` verifica tres invariantes baratas:

- el orden de los estilos cargados desde la plantilla base;
- que cada referencia `var(--token)` tenga una definición en las hojas de la aplicación;
- que existan reglas para los contratos compartidos de tarjeta, encabezados, formulario, estado vacío, tabla y paginación.

Ejecutar con `npm run check:css-contracts`. Esta comprobación no sustituye Stylelint, una inspección de especificidad ni Playwright/screenshot review; tampoco detecta conflictos semánticos entre dos reglas que estén bien formadas.

## Reglas para cambios nuevos

1. Preferir tokens y clases de componente semánticas frente a selectores de etiquetas globales o selectores profundamente anidados.
2. Evitar `!important`; si un override es imprescindible, documentar el motivo y limitar su alcance.
3. No definir tokens de marca locales a un componente si el design system ya cubre el significado.
4. Añadir estado focus-visible, disabled, pending, error y reduced-motion cuando el control lo requiera.
5. No cambiar orden, extraer hojas o compactar selectores sin pruebas y capturas antes/después a 320/375/768/1280/1440px.

## Limitación de esta entrega

No se ha realizado una refactorización masiva de reglas ni se afirma que haya bajado la especificidad total; el objetivo del cambio es hacer comprobables los contratos y preparar una migración incremental con menos riesgo.
