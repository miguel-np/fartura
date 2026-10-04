# Arquitectura de navegación

Fartura usa una navegación orientada a las tres tareas principales del producto: descubrir recetas, buscar y acceder al espacio personal.

## Escritorio

### Usuario anónimo

La cabecera expone:

- **Fartura** → inicio.
- **Recetas** → catálogo público e inicio de descubrimiento.
- **Colecciones** → acceso a la funcionalidad de colecciones; mientras no exista el destino público definido en #100, un usuario anónimo es dirigido a acceso.
- **Buscar recetas** → búsqueda siempre visible.
- **Acceder** → entrada al espacio autenticado.
- Selector de idioma.

### Usuario autenticado

La cabecera mantiene:

- **Recetas**.
- **Colecciones**.
- **Favoritos**.
- **Buscar recetas**.
- **Mi perfil** como entrada al menú personal.

El menú de **Mi perfil** agrupa acciones secundarias que no deben competir con el catálogo: perfil, recetas propias para usuarios editoriales, administración para administradores y salir.

## Móvil

La navegación principal se reduce a cuatro destinos persistentes:

**Inicio | Explorar | Favoritos | Perfil**

La búsqueda permanece visible en la cabecera para que no quede oculta detrás de una interacción adicional.

Los estados activos se exponen visualmente y mediante aria-current="page". La navegación no depende de hover y los controles mantienen un tamaño táctil accesible.

## Reglas para futuras vistas

Toda nueva funcionalidad de navegación debe tener un destino real y una acción definida. No se debe añadir una entrada principal para una herramienta administrativa o secundaria si puede vivir dentro del espacio personal.

La navegación debe conservar la separación entre catálogo público y espacio personal, mantener la búsqueda accesible y reutilizar los mismos estados activo, foco, teclado y responsive.

La implementación de #97 no adelanta la arquitectura pública de colecciones de #100. Hasta que exista ese destino, la entrada anónima de Colecciones conduce a autenticación en lugar de enlazar a una página vacía.
