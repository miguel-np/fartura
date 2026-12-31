# Sistema de diseño de Fartura

## Propósito

`public/styles/design-system.css` es la fuente de verdad para el lenguaje visual transversal. Define tokens de color, tipografía, espaciado, radios, elevación, foco, motion, tamaños de control y aliases compatibles con la capa existente.

La capa `public/styles/premium.css` consume estos tokens para sus patrones de experiencia y no mantiene una segunda paleta ni una segunda escala de radios/sombras.

Los nombres históricos `--fartura-*` son alias de las variables `--ds-*` en la hoja del sistema. El control de CSS recorre todas las hojas de `public/styles` y rechaza la redefinición de estos alias en `premium.css`.

En acceso móvil, el título de página identifica la tarea y la tarjeta muestra directamente las instrucciones y el formulario. A 375 × 812 los enlaces de recuperación quedan por encima de la navegación inferior. En administración, la introducción orienta hacia las opiniones y denuncias pendientes en español y gallego.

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
- **Navigation:** mantiene foco, aria-current y la navegación móvil.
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
- `premium.css`: composición premium y patrones, consumiendo tokens del sistema.
- Twig macros/partials: contratos semánticos y markup accesible.

### Espacio personal

El perfil es el hub de actividad personal, pero mantiene separadas identidad pública, controles de cuenta/seguridad y accesos a la actividad de cocina. La composición de referencia usa dos columnas en escritorio y una en móvil.

La actividad se presenta como una tira única de cifras enlazables. Las opiniones propias muestran el estado mediante badge semántico y las acciones irreversibles usan una variante visual de peligro que conduce a la pantalla de confirmación correspondiente.

## Definition of Done

Antes de cerrar una superficie:

- reutiliza tokens y patrones existentes;
- contempla normal, hover, focus, pressed, disabled y error cuando aplique;
- mantiene keyboard + reduced motion;
- evita overflow horizontal en móvil;
- no crea una segunda variante con la misma semántica;
- no rompe los callers existentes de los partials Twig.


## Composición editorial transversal

El sistema visual se aplica a toda la aplicación mediante una gramática compartida, no mediante una copia de la Home.

Patrones de composición que deben reutilizarse en nuevas pantallas:

- **Page header:** `.page-header` para título, contexto, introducción y acción principal.
- **Section header:** `.section-header` para separar descubrimiento, contenido y áreas de gestión.
- **Surface:** `.form-card`, `.dashboard-card`, `.recipe-header`, `.recipe-aside` y las tarjetas personales comparten borde, radio, elevación y foco.
- **Feedback:** `.status`, `.flash` y `.empty-state` mantienen una salida útil y consistente.
- **Dense content:** `.table-wrapper` encapsula el overflow horizontal deliberado.
- **Navigation controls:** botones, paginación y acciones inline comparten targets y foco accesible.
- **Motion:** las transiciones son enhancement y respetan `prefers-reduced-motion: reduce`.

Las pantallas pueden cambiar densidad o composición según contexto, pero no deben introducir una segunda escala visual equivalente.

## Contrato de microinteracciones y movimiento

- El movimiento nunca comunica por sí solo un estado funcional; botones, progreso y feedback conservan su semántica sin transición.
- La escala de motion usa los tokens fast/base/slow (140/180/280 ms). Las animaciones de entrada son decorativas y no retrasan el contenido SSR.
- `visual-polish.js` debe conservar un fallback visible si `IntersectionObserver` no existe y no debe inyectar estilos inline incompatibles con la CSP.
- Con `prefers-reduced-motion: reduce`, no se aplica la clase que activa reveals y CSS fuerza opacidad visible, transformación neutra y ausencia de animación/transición para cubrir cambios de preferencia en ejecución.
- Foco visible, orden de teclado y targets de al menos 44px tienen prioridad sobre hover, elevación, zoom de imagen o reveal.
- Para validar un cambio se deben ejecutar las pruebas de navegador con preferencia normal, reduced motion y `IntersectionObserver` no disponible. Registrar el SHA y el resultado real; la existencia del test no cuenta como ejecución.
