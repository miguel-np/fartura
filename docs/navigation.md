# Arquitectura de navegación de Fartura

Esta arquitectura define la navegación pública y el espacio personal de Fartura, manteniendo separadas las tareas de descubrimiento, búsqueda y cuenta.

## Escritorio

La cabecera prioriza las acciones frecuentes del producto:

- **Fartura** vuelve al inicio y al descubrimiento.
- **Recetas** es la entrada principal al catálogo público.
- **Colecciones** permanece visible. Las colecciones forman parte del espacio personal: requieren autenticación y las personas anónimas son dirigidas a acceso, evitando enlaces a páginas sin utilidad.
- **Buscar recetas** permanece visible y operativo.
- Las personas autenticadas tienen **Favoritos**, **Mi perfil** y una acción destacada para compartir una receta.
- **Más** agrupa Mis recetas, Administración y Salir, evitando que acciones secundarias compitan con el catálogo.
- El selector de idioma sigue siendo accesible.

Los destinos principales indican su estado con `aria-current="page"`. El menú secundario usa details/summary, no depende de hover y mantiene navegación por teclado.

## Móvil

La navegación persistente se reduce a:

**Inicio | Explorar | Favoritos | Crear | Perfil**

Portada y resultados tienen un único buscador en el contenido principal. Las demás vistas lo ofrecen en la cabecera. La cabecera móvil se desplaza con la página para dejar libres los destinos de los enlaces internos. Favoritos, Crear y Perfil llevan a acceso para personas anónimas y conservan así una acción útil en lugar de mostrar enlaces muertos.

Las pruebas E2E validan esta navegación con una vista explícita de 375 px de ancho, además de los recorridos de escritorio.

## Reglas para futuras vistas

Una nueva entrada principal debe representar una acción frecuente y tener un destino funcional. Las herramientas administrativas o de mantenimiento deben permanecer secundarias.

Los cambios de navegación deben conservar siempre:

- estados activos claros y accesibles;
- foco visible y controles manejables por teclado;
- ausencia de overflow horizontal en móvil;
- separación entre catálogo público y espacio personal;
- compatibilidad con los destinos reales existentes;
- búsqueda accesible sin una interacción adicional.

La navegación no crea una segunda ruta de descubrimiento y mantiene las colecciones como destino del espacio personal hasta que exista una necesidad de producto distinta.
