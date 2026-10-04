# Arquitectura de navegación de Fartura

Esta arquitectura aplica la issue #97 sobre la base UX consolidada en #94 y separa claramente descubrimiento público, búsqueda y espacio personal.

## Escritorio

La cabecera se organiza alrededor de las tareas que deben estar siempre a mano:

- **Fartura** vuelve al inicio y al descubrimiento.
- **Recetas** es la entrada principal al catálogo público.
- **Colecciones** está siempre visible. Para personas anónimas apunta a acceso hasta que exista la experiencia pública de colecciones definida en #100; no enlaza a una página vacía.
- **Buscar recetas** permanece visible en la cabecera.
- Las personas autenticadas tienen **Favoritos** y **Mi perfil** como accesos directos.
- Las acciones secundarias de cuenta (**Mis recetas**, **Administración** y **Salir**) quedan agrupadas bajo **Más**, sin competir con el recorrido de descubrimiento.
- El idioma permanece accesible sin introducir otra acción de navegación principal.

Los destinos principales exponen aria-current="page" cuando están activos. Los controles no dependen de hover y el menú secundario usa el control nativo details/summary, por lo que también es navegable con teclado.

## Móvil

La navegación persistente se reduce a:

**Inicio | Explorar | Favoritos | Perfil**

La búsqueda permanece en la cabecera y por tanto no queda escondida detrás de un menú.

En personas anónimas, Favoritos y Perfil conducen a acceso; siguen siendo acciones útiles y no enlaces muertos.
El breakpoint de móvil se valida con una vista de 375px de ancho y la cabecera conserva la búsqueda como acción transversal.

## Reglas de arquitectura

Las nuevas entradas principales deben representar una acción frecuente del producto y tener un destino funcional. Las herramientas administrativas o acciones de mantenimiento deben permanecer secundarias.

La navegación móvil no replica todos los enlaces de escritorio: conserva las cuatro acciones más frecuentes y mantiene búsqueda como acción transversal.

Los cambios de navegación #97 deben conservar:

- estados activos claros y accesibles;
- foco visible y controles manejables por teclado;
- ausencia de overflow horizontal en móvil;
- separación entre catálogo público y espacio personal;
- compatibilidad con los destinos reales existentes.

La implementación de #97 no adelanta la arquitectura pública de #100 ni crea una segunda ruta de descubrimiento.
