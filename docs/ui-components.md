# Componentes UI Twig

La capa UI reutilizable de Fartura usa Twig puro mediante macros y partials. El lenguaje visual transversal está centralizado en `public/styles/design-system.css`; `app.css` y `premium.css` consumen esos tokens.

## Contratos

### components/_macros.html.twig

- `action_link(label, href, variant='primary', size='default', attrs={})`
- `button(label, type='submit', variant='primary', size='default', attrs={})`
- `badge(label, variant='neutral', attrs={})`
- `status(message, variant='info', live='polite', attrs={})`
- `field(id, label, value='', type='text', name=null, required=false, help=null, error=null, autocomplete=null, attrs={})`

Las macros aceptan atributos HTML mediante `attrs` para extender contratos sin duplicar markup.

### Partials

- `_navigation.html.twig`: cabecera, navegación, búsqueda y acciones de cuenta.
- `_flash_messages.html.twig`: mensajes flash con semántica status/alert.
- `_recipe_card.html.twig`: tarjeta de receta; mantiene title/url y admite description/meta, además de imagen, eyebrow y footer opcionales.
- `_empty_state.html.twig`: estado vacío con mensaje y enlace opcional.
- `_pagination.html.twig`: paginación accesible.

## Variantes

Las acciones mantienen una jerarquía explícita:

- `primary`: acción principal.
- `secondary`: alternativa equivalente.
- `ghost`: acción contextual.
- `danger`: acción destructiva.

Las variantes no se crean localmente si ya existe el mismo significado en el sistema.

## Accesibilidad

- foco visible mediante token global;
- targets táctiles ≥44px cuando el patrón aplica;
- estados comunicados con `role`/`aria-live` cuando corresponde;
- reduced motion;
- soporte de atributos ARIA mediante `attrs`.

## Fuente de verdad

Para color, tipografía, spacing, radios, elevación, motion y estados reutilizables consultar [Sistema de diseño](design-system.md).


## Patrones de pantalla compartidos

Las siguientes clases forman parte del contrato visual reutilizable:

- `.page-header`
- `.section-header`
- `.form-card` / `.form-wide`
- `.empty-state` / `.status` / `.flash`
- `.table-wrapper`
- `.pagination`

Las variaciones de producto deben resolverse sobre esta semántica y no mediante estilos equivalentes aislados en una plantilla.
