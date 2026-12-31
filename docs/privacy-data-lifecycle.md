# Privacidad y ciclo de vida de datos

## Inventario

| Categoría | Finalidad | Retención | Tratamiento al cerrar la cuenta |
| --- | --- | --- | --- |
| Identidad (email, nombre público, estado) | Autenticación y perfil | Mientras la cuenta exista | El email se sustituye por un identificador no contactable y el nombre pasa a «Usuario eliminado» |
| Credenciales | Autenticación | Mientras la cuenta exista | El hash se sustituye por un valor aleatorio inutilizable |
| Verificación de email | Seguridad de cuenta | Mientras sea necesario | Se elimina |
| Sesiones | Mantener sesiones autenticadas | Máximo TTL configurado del registro de sesión | Invalidación de acceso en la transacción y limpieza de registros pendiente de confirmación |
| Tokens temporales | Verificación y recuperación | Hasta caducidad; limpieza con el comando de mantenimiento (30 días) | Eliminación inmediata |
| Favoritos | Funcionalidad personal | Mientras la cuenta exista | Eliminación |
| Colecciones | Funcionalidad personal | Mientras la cuenta exista | Eliminación de colección e ítems |
| Opiniones | Contenido público y confianza | Mientras el contenido sea útil para la comunidad | Se conserva el contenido; la cuenta autora queda anonimizada |
| Recetas propias | Catálogo público y continuidad editorial | Mientras la receta esté publicada o sea necesaria para integridad | Se conserva; el autor queda anonimizado |
| Imágenes privadas | Publicación y procesado de recetas | Mientras el asset exista | Retirada de referencias y registro en la transacción; eliminación del objeto mediante tareas persistentes |
| Denuncias | Moderación, abuso e integridad | 730 días desde creación si están resueltas, sujeto a ejecutar la limpieza | Se conserva mientras sea necesario y se elimina tras el plazo |
| Auditoría y seguridad | Detección de abuso, seguridad y trazabilidad | Según necesidad operativa | Solo identificadores internos/pseudónimos; nunca secretos |
| Analítica de producto | Métricas agregadas de descubrimiento y funnel | Política de 90 días con poda programada por operaciones | Se elimina el vínculo con la cuenta (`user_id=NULL`) al cerrar la cuenta |

La limpieza de tokens temporales y denuncias resueltas se ejecuta mediante `php bin/console privacy:cleanup`. El comando aplica los plazos descritos cuando se ejecuta y recupera hasta 100 tareas pendientes de cierre de cuenta por ejecución. Un resultado de fallo conserva las obligaciones y permite reintentar. La planificación y verificación corresponden a operaciones.

## Exportación

Desde una sesión autenticada, `GET /es/cuenta/privacidad/exportar` o `GET /gl/conta/privacidade/exportar` descarga la información de la cuenta en JSON.

La exportación incluye identidad, recetas propias, favoritos, colecciones, opiniones, denuncias realizadas y metadatos de imágenes. No incluye hashes de contraseña, secretos 2FA, identificadores de sesión ni tokens temporales. La lectura de datos está separada del cierre de cuenta: el caso de uso recibe exclusivamente los campos exportables de la identidad autenticada y su adaptador PostgreSQL agrupa las relaciones por propietario. No se envían credenciales ni se realizan modificaciones durante la exportación.

La analítica de producto no contiene contenido libre ni datos de contacto; sus eventos se desvinculan del UUID de cuenta al cerrarla; la correlación pseudónima de sesión sigue su política de retención.

## Eliminación y anonimización

La cuenta no se elimina físicamente porque recipe.author_id y otros registros de integridad necesitan una referencia estable. En su lugar el caso de uso elimina datos identificativos y desactiva la cuenta, manteniendo una referencia interna:

- email no contactable y nombre público genérico;
- cuenta desactivada;
- credenciales y 2FA invalidados;
- acceso de sesiones existentes invalidado por la versión de sesión, con limpieza del registro de sesiones en segundo plano;
- favoritos y colecciones eliminados;
- contenido público mantenido sin identidad personal;
- referencias a medios privados y registros retirados, con borrado de originales y variantes pendiente de confirmación en almacenamiento;
- eventos de analítica desvinculados de la cuenta.

La anonimización, los cambios de registros y la creación de obligaciones de limpieza se confirman juntos en PostgreSQL. Un fallo de base de datos revierte estos cambios y no inicia la limpieza externa. Tras confirmar, Messenger procesa originales, variantes y registros de sesión; el comando de mantenimiento permite recuperar las tareas pendientes aunque el despacho falle. Las tareas se completan únicamente tras una operación satisfactoria, son idempotentes, y los reintentos no vuelven a activar la cuenta. Las referencias de portada quedan desvinculadas; el procesamiento de medios adquiere un bloqueo por cuenta activa y las escrituras tardías no pueden crear registros de una cuenta inactiva. Los eventos analíticos tardíos pierden la referencia a la cuenta.

La operación mantiene las referencias necesarias para integridad y auditoría. El almacenamiento de objetos y la base de datos tienen límites de consistencia diferentes; el cierre no equivale a una garantía de borrado físico inmediato en todos los sistemas ni en copias históricas.

## Minimización de logs

Los eventos de seguridad usan el identificador interno de usuario cuando necesitan correlación. No deben registrar email, contraseñas, tokens, códigos 2FA, identificadores de sesión ni cabeceras completas. Los logs de aplicación se emiten a stderr; la retención final de esos logs debe configurarse con el mismo o menor horizonte que la necesidad operativa. Cada petición HTTP usa un identificador aleatorio de correlación, sin incluir datos de la cuenta. Las trazas operativas filtran los argumentos de las excepciones; no deben recopilar cuerpos de petición, tokens, cookies, contraseñas ni cabeceras completas.

La analítica de producto está separada de los logs operativos y sigue el [contrato de analítica](product-analytics.md).

## Valoraciones de recetas

La exportación incluye `ratings`, exclusivamente las puntuaciones de la cuenta (`recipe_id`, `rating`, `created_at`, `updated_at`); los registros históricos de opiniones se conservan en `reviews`. El cierre de cuenta elimina sus valoraciones independientes dentro de la misma transacción de cierre, sin alterar las de otros usuarios ni borrar las opiniones retenidas según la política existente. Desactivar opiniones de una receta no elimina datos ni impide exportar los textos propios.
