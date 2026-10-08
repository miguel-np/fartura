# Responsive y resiliencia de layout

Fartura mantiene un responsive basado en reglas compartidas, no en excepciones por pantalla.

## Breakpoints de referencia

Los controles E2E cubren cinco anchos representativos:

- 320 px: móvil pequeño.
- 375 px: móvil estándar.
- 768 px: tablet.
- 1280 px: portátil.
- 1440 px: escritorio.

Los componentes pueden adaptar sus propios puntos de ruptura cuando existe una razón de contenido, pero las reglas generales deben seguir estos principios.

## Invariantes

- Los contenedores principales pueden encogerse hasta el ancho disponible y sus hijos de flex/grid usan min-inline-size: 0 cuando corresponda.
- Los títulos, etiquetas, metadata y botones aceptan texto largo y hacen wrapping antes de ampliar el documento.
- Las rejillas utilizan mínimos compatibles con el ancho disponible para evitar columnas frágiles.
- Las imágenes y otros medios nunca fuerzan un ancho mayor que su contenedor.
- El overflow horizontal solo se usa deliberadamente en superficies preparadas para ello, como tablas y contenido preformateado.
- Los formularios y acciones siguen siendo utilizables con objetivos táctiles de tamaño suficiente.
- prefers-reduced-motion desactiva el scroll suave y las transiciones/animaciones de la capa responsive.
- Las pruebas de navegador comprueban overflow accidental en contenido público y prueban contenido artificialmente largo a un tamaño de texto aumentado.

## Regla para nuevas pantallas

Una nueva pantalla debe reutilizar los contenedores, grids y patrones de formulario existentes. Evita introducir anchos fijos salvo que exista un motivo explícito y acompáñalos de un límite relativo al viewport.
