# Sistema de diseño de Fartura

## Propósito

`public/styles/design-system.css` es la fuente de verdad para el lenguaje visual transversal. Define tokens de color, tipografía, espaciado, radios, elevación, foco, motion, tamaños de control y aliases compatibles con la capa existente.

La capa `public/styles/premium.css` de la Fase 04 consume estos tokens para sus patrones de experiencia y no mantiene una segunda paleta ni una segunda escala de radios/sombras.

## Principios

1. **Editorial y funcional.** La estética gastronómica acompaña al contenido y no compite con las acciones.
2. **Una semántica, un patrón.** El mismo tipo de acción comparte tamaño, contraste, estados y foco.
3. **Contenido antes que ornamento.** La jerarquía procede de contenido, tipografía y espaciado antes que de sombras o efectos.
4. **Accesibilidad por defecto.** Foco visible, targets táctiles, estados semánticos y reduced motion forman parte del contrato.
5. **Progressive enhancement.** Los journeys existentes siguen funcionando sin depender de una librería de UI externa.

## Tokens

### Color

- `--ds-color-canvas`, `--ds-color-surface`, `--ds-color-surface-raised`: superficies.
- `--ds-color-text`, `--ds-color-text-muted`, `--ds-color-text-subtle`: jerarquía tipográfica.
- `--ds-color-primary`, `--ds-color-primary-hover`, `--ds-color-primary-pressed`: acciones de marca.
- `--ds-color-accent`: énfasis secundario.
- `--ds-color-border`, `--ds-color-border-strong`: separación.
- `--ds-color-focus` y `--ds-focus-ring`: foco visible independiente del estado del componente.
- Grupos `success`, `warning`, `error`, `info`: feedback semántico.
- Tokens de badges: draft, archived, pending y optional.

### Tipografía

El cuerpo usa una pila de sistema; los titulares usan una serif editorial con fallback local. La escala está disponible desde xs hasta 6xl y el sistema evita fuentes remotas.

### Espaciado

La escala 2xs → 5xl sirve para layout, controles, agrupación y separación de contenido. Los nuevos componentes no deben introducir valores arbitrarios cuando exista un token equivalente.

### Radios y elevación

- sm: controles compactos.
- md: chips y superficies pequeñas.
- lg: cards y bloques principales.
- xl: diálogos y superficies destacadas.
- pill: chips de estado.

Las sombras xs → xl expresan jerarquía de superficie y no decoración.

### Motion

Fast/base/slow se mantienen en 140/180/280 ms. Los patrones no esenciales se desactivan con `prefers-reduced-motion: reduce`.

## Patrones y estados

- **Acciones:** primary, secondary, ghost y danger.
- **Feedback:** status info/success/warning/error.
- **Loading:** skeleton sin ocultar contenido útil.
- **Empty:** explica la ausencia y ofrece una siguiente acción.
- **Error:** comunica el problema y permite recuperación sin exponer detalles internos.
- **Disabled/pending:** conserva affordance y evita doble envío.
- **Recipe card:** acepta contenido básico existente y variantes opcionales de imagen, eyebrow y footer; las variables opcionales usan defaults Twig para no romper callers legacy.
- **Navigation:** mantiene foco, aria-current y la navegación móvil de la Fase 04.
- **Cocina:** el patrón interactivo existente permanece en `premium.css`; sus tokens px derivan del design system.

## Contratos de accesibilidad

- Targets de interacción: mínimo 44px cuando el patrón lo permite.
- Foco visible y consistente.
- Estados con semántica ARIA cuando corresponde.
- No depender solo del color para comunicar un estado.
- Reduced motion para animaciones no esenciales.

## Capas

- `design-system.css`: tokens, aliases y primitives reutilizables.
- `app.css`: layout y reglas de aplicación, consumiendo los aliases.
- `premium.css`: composición premium y patrones específicos de Fase 04, consumiendo tokens del sistema.
- Twig macros/partials: contratos semánticos y markup accesible.

### Espacio personal

El perfil es el hub de actividad personal, pero mantiene separadas tres responsabilidades: identidad pública, controles de cuenta/seguridad y accesos a la actividad de cocina. La composición de referencia usa dos columnas en escritorio (identidad y cuenta a la izquierda, accesos directos a la derecha) y colapsa a una sola columna en móvil.

El resumen de actividad se presenta como una tira única de cifras enlazables (favoritos, colecciones, opiniones y recetas cuando aplique). Las opiniones propias muestran el estado mediante badge semántico, no solo por color. Las acciones irreversibles, como el cierre de cuenta, usan la variante visual de peligro y conducen a la pantalla de confirmación correspondiente.

## Definition of Done

Antes de cerrar una superficie:

- reutiliza tokens y patrones existentes;
- contempla normal, hover, focus, pressed, disabled y error cuando aplique;
- mantiene keyboard + reduced motion;
- evita overflow horizontal en móvil;
- no crea una segunda variante con la misma semántica;
- no rompe los callers existentes de los partials Twig.
