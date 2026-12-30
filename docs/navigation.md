# Arquitectura de navegación de Fartura

Esta arquitectura define la navegación pública y el espacio personal de Fartura, manteniendo separadas las tareas de descubrimiento, búsqueda y cuenta.

## Escritorio

La cabecera prioriza las acciones frecuentes del producto:

- **Fartura** vuelve al inicio y al descubrimiento.
- **Recetas** es la entrada principal al catálogo público.
- **Colecciones** permanece visible. Las colecciones forman parte del espacio personal: requieren autenticación y las personas anónimas son dirigidas a acceso, evitando enlaces a páginas sin utilidad.
- **Buscar recetas** permanece visible y operativo salvo en acceso y registro, donde el formulario es la acción principal y Explorar sigue llevando directamente al catálogo.
- Las personas autenticadas tienen **Favoritos** y **Mi perfil**. Solo el autor designado tiene la acción destacada **Nueva receta**.
- **Más** agrupa Mis recetas únicamente para el autor designado, Administración únicamente para moderadores con permiso y Salir, evitando enlaces a destinos inaccesibles.
- El selector de idioma sigue siendo accesible.

Los destinos principales indican su estado con `aria-current="page"`. El menú secundario usa details/summary, no depende de hover y mantiene navegación por teclado.

## Móvil

La navegación persistente se reduce a:

Para visitantes y lectores: **Inicio | Explorar | Favoritos | Colecciones | Perfil**. Solo para el autor designado: **Inicio | Explorar | Favoritos | Crear | Perfil**; puede acceder a sus colecciones desde su perfil.

Portada y resultados tienen un único buscador en el contenido principal. Las demás vistas lo ofrecen en la cabecera, excepto acceso y registro, que conservan Explorar e idioma para priorizar el formulario. La cabecera móvil se desplaza con la página para dejar libres los destinos de los enlaces internos. Favoritos, Colecciones y Perfil conservan su destino real: para personas anónimas el servidor solicita acceso y devuelve a la pantalla elegida tras autenticar, incluido el segundo factor de lectores. Las opiniones devuelven a la sección correspondiente de la receta; el acceso directo conserva el idioma. La interfaz refleja el permiso editorial verificado en servidor, no lo sustituye.

Las pruebas E2E validan esta navegación con una vista explícita de 375 px de ancho, además de los recorridos de escritorio.

## Acceso, registro y recuperación de cuenta en ES/GL

Los enlaces de acceso, registro y peticiones públicas de recuperación/verificación conservan el idioma y llevan al formulario equivalente. Las URLs tradicionales en castellano `/recuperar-contrasena` y `/verificar-email` se mantienen compatibles; sus variantes gallegas son `/gl/recuperar-contrasinal` y `/gl/verificar-correo`. Los enlaces de un solo uso conservan el idioma en que se solicitaron. El selector de idioma no se renderiza en URLs con credenciales temporales para no copiarlas a un destino alternativo; la recuperación de un enlace caducado requiere una nueva solicitud. Las respuestas de token siguen sin caché ni referencia.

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
