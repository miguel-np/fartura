# Arquitectura

## Decisión

Fartura se construye como un monolito modular Symfony. La aplicación se organiza por dominios y capas.

El objetivo de producción es mantener separadas las responsabilidades y evitar que consultas de listado o restricciones de concurrencia dependan únicamente de la lógica HTTP.

## Frontend

Fartura usa renderizado del lado del servidor con Twig como modelo por defecto para páginas de contenido, SEO y navegación.

Las interacciones pequeñas y medianas se implementan mediante mejora progresiva y JavaScript aislado, sin convertir la aplicación completa en una SPA. Cuando una interacción reutilizable justifique un framework, se prioriza Symfony UX/Stimulus por su integración con Twig y el ciclo HTTP existente. No se introduce React como framework global.

El editor de recetas puede evolucionar a un componente Vue aislado si necesita edición compleja (reordenación, subida de medios, autosave o validación interactiva). Esa decisión debe mantenerse localizada y no convertir el resto de Fartura en una SPA.

Los contratos de UI no deben depender de HTML concreto: los flujos interactivos nuevos deben poder consumir los casos de uso mediante endpoints HTTP estables o formularios semánticos, manteniendo separada la lógica de dominio.

## Módulos

El [inventario de módulos](../README.md#arquitectura) sigue la configuración de [Deptrac](../deptrac.yaml). `Discovery` mantiene la política de ranking que consumen búsqueda, recetas y colecciones. `Analytics` registra eventos e informes de producto. `Privacy` implementa la exportación y el cierre de cuentas. Los puertos `CollectionReadRepository`, `FavoriteRecipeReadRepository` y `RecipeReviewReadRepository` de `Review` separan las lecturas de comunidad de la lógica de escritura. Cada lectura localizada conserva el idioma de contenido elegido, de modo que los enlaces de favoritos, colecciones y opiniones personales mantienen la identidad de la receta aunque exista el mismo slug en otro idioma. Sus adaptadores PostgreSQL utilizan la relación compartida `PublicRecipeReadRelation`: receta no retirada ni moderada como oculta, versión publicada de la misma receta y localización publicada con slug público vigente. `PublicRecipeReadAccess` aplica esta elegibilidad a los fragmentos públicos de comunidad; no equivale a la comprobación de moderación aislada ni afecta al acceso editorial autorizado. El recuento no modifica la pertenencia a colecciones. El descubrimiento de inicio aplica esta misma relación antes de escoger un idioma de contenido por receta, por lo que una traducción disponible sigue siendo visible si la preferida no cumple la elegibilidad. Los criterios de ranking y los límites de candidatos conservan su propio contrato. Búsqueda, perfil público y métricas de autor reutilizan la misma elegibilidad: una localización nunca se atribuye a una versión de otra receta, y sus traducciones no multiplican los recuentos. El informe de autor delega las lecturas a un puerto de métricas agregadas. Las consultas de localizaciones, alternates SEO, sitemap y redirecciones de slugs antiguos comparten la misma relación. La resolución de una URL sin idioma de contenido explícito respeta la receta preferida: si está oculta no cambia silenciosamente a otra receta con el mismo slug. Véase el [contrato de visibilidad pública y sus planes de lectura](public-recipe-visibility.md).

## Tokens de seguridad

La emisión de un nuevo token de verificación o recuperación bloquea la cuenta activa y sustituye los tokens anteriores del mismo tipo en una única transacción. Si la identidad de la cuenta ha cambiado desde la solicitud, no se emite otro token. El consumo vuelve a comprobar la vigencia del token bajo el mismo orden de bloqueo (cuenta, luego token), compartido con el cierre de cuenta. Durante la recuperación de contraseña, el estado del segundo factor se obtiene de la cuenta actualizada y un código de recuperación se consume en la misma transacción que el cambio de contraseña.

## Validación de sesiones

El proveedor de usuarios vuelve a consultar la cuenta en PostgreSQL al recuperar una sesión autenticada. Las cuentas desactivadas, no verificadas o cuya versión de sesión ya no coincide se rechazan antes de ejecutar el controlador, incluso si su sesión Redis todavía existe. Se mantienen los controles de Symfony sobre identidad, contraseña y roles. La versión persistida no depende de la eliminación de la sesión en caché.

## Cambios de credenciales

Los cambios de contraseña y correo, y la revocación global de sesiones, se delegan a un caso de uso de seguridad. Tras bloquear la cuenta se comprueban la identidad y la versión de sesión actuales, la contraseña y el segundo factor cuando corresponde. La modificación, el consumo del código de recuperación, la invalidación de los tokens anteriores y la nueva verificación de correo forman una transacción de PostgreSQL. El cierre de las sesiones almacenadas en Redis y el envío de correo ocurren después del commit; una incidencia de almacenamiento o transporte no deshace la versión persistida ni reactiva credenciales anteriores.

## Editor de recetas

El formulario de borradores normaliza los valores HTML antes de construir el contrato tipado de receta. Los valores ausentes se distinguen de los formatos inválidos y la interfaz conserva los campos válidos al devolver un error de validación. La factoría de versiones usa el mismo contrato para formularios y JSON, sin trasladar conversiones de entrada a las invariantes del dominio. Los identificadores y slugs publicados siguen siendo responsabilidad del servidor.

## Capas

- Domain: invariantes y objetos de negocio.
- Application: casos de uso y orquestación.
- Infrastructure: persistencia y adaptadores.
- UI: HTTP, CLI y Messenger.

## Reglas

- Domain no depende de Infrastructure.
- Un módulo no accede a Infrastructure interna de otro.
- Shared es mínimo y contiene únicamente contratos verdaderamente transversales.
- DTOs separan contratos de persistencia.
- Integraciones externas detrás de puertos.
- Las invariantes que pueden romperse por concurrencia se refuerzan también en PostgreSQL.
- Las consultas de listado no deben reconstituir agregados completos sin necesidad.
- Las identidades entre agregados usan identificadores estables, no emails.
- Deptrac verifica los límites entre módulos mediante `deptrac.yaml` y la independencia del dominio mediante [deptrac-domain.yaml](../deptrac-domain.yaml). El dominio puede utilizar PHP y sus modelos de negocio, pero no depende de la capa de aplicación, infraestructura, UI ni bibliotecas externas. `composer architecture` y `make deptrac` ejecutan ambos controles. Las restricciones adicionales de aplicación, infraestructura y UI deben incorporarse a medida que se desacoplan los casos de uso; el control de dominio no sustituye al de módulos.

## Frontera de aplicación

Además de la dependencia entre módulos y la independencia del dominio, `composer architecture` aplica una comprobación incremental (`deptrac-application.yaml`): la capa de aplicación de Recipe, Review, Analytics, Discovery, Collection, Search y Privacy no puede importar adaptadores UI o Infrastructure del proyecto. Los adaptadores llaman a la aplicación y las interfaces se mantienen en el lado consumidor. La comprobación no introduce un baseline ni excepciones en los módulos cubiertos; las bibliotecas externas se siguen evaluando por separado del límite entre capas. User todavía contiene dependencias explícitas de la persistencia que requieren una migración propia antes de ampliar el alcance.
