# Analítica de producto

Fartura utiliza una implementación de analítica de producto propia y ligera. No se carga ningún SDK de terceros en las páginas públicas.

## Contrato

El contrato actual es \`schema_version=1\` y los nombres de evento son finitos y versionables:

| Evento | Propiedades |
| --- | --- |
| \`recipe_impression\` | \`recipe_id\`, \`surface\`, \`locale\`, opcional \`rank\` |
| \`recipe_opened\` | \`recipe_id\`, \`locale\` |
| \`homepage_recipe_clicked\` | \`recipe_id\`, \`surface=home\`, \`locale\`, \`rank\` |
| \`search_started\` | \`surface\`, \`locale\` |
| \`search_no_results\` | \`surface=search\`, \`locale\`, \`result_count=0\` |
| \`search_result_clicked\` | \`recipe_id\`, \`surface=search\`, \`locale\`, \`rank\` |
| \`autocomplete_selected\` | \`recipe_id\`, \`surface=search\`, \`locale\`, \`rank\` |
| \`favorite_added\` / \`favorite_removed\` | \`recipe_id\`, \`locale\` |
| \`review_published\` | \`recipe_id\`, \`locale\` |
| \`related_recipe_clicked\` | \`recipe_id\`, \`surface=related\`, \`locale\`, \`rank\` |
| author_profile_opened | locale; sin ID del perfil visitado |
| author_recipe_clicked | recipe_id, surface=author_profile, locale, rank |
| \`collection_entered\` / \`collection_exited\` | \`locale\`, opcional \`collection_id\` y \`surface\` |
| \`recipe_shared\` | \`recipe_id\`, \`locale\` |
| \`cooking_mode_started\` / \`cooking_mode_exited\` | \`recipe_id\`, \`locale\` |
| \`cooking_step_completed\` | \`recipe_id\`, \`locale\`, \`step_number\` |

Los eventos se envían a \`POST /api/analytics/events\`.
Las aperturas de perfil se cuentan de forma agregada por idioma sin almacenar el ID del perfil visitado ni un historial de visitas por autor. Los clics de continuación se aceptan para surface=author_profile y se agregan como eventos, no como usuarios únicos.

## Sesiones y usuarios

Las sesiones anónimas se correlacionan mediante un HMAC del identificador de sesión de Symfony usando el secreto de aplicación. La base de datos nunca recibe el identificador de sesión en claro.

Cuando el usuario está autenticado se conserva únicamente su UUID interno. No se almacenan email, nombre público, dirección IP, user-agent, URL completa, referer ni texto libre de búsqueda.

## Cardinalidad y minimización

El servidor valida y normaliza todas las propiedades. Los identificadores están limitados a UUID, \`surface\` y \`locale\` usan enumeraciones, y \`rank\`, \`result_count\` y \`step_number\` tienen límites numéricos.

Las búsquedas no almacenan el texto consultado. Los eventos de búsqueda sin resultados permiten medir frecuencia y tasa de no-resultados sin crear un perfil de términos asociado a una persona.

## Métricas

\`php bin/console product-analytics:report --days=7\` expone métricas agregadas recalculadas sobre los eventos:

- sesiones;
- búsquedas iniciadas y búsquedas sin resultados;
- tasa de búsquedas sin resultados;
- impresiones y aperturas de receta;
- tasa de apertura de receta;
- impresiones y CTR de resultados de búsqueda;
- impresiones y CTR de recetas de homepage;
- favoritos añadidos y tasa de guardado;
- aperturas agregadas de perfiles de autor y clics desde perfiles hacia recetas; se cuentan eventos, no usuarios únicos.
- En el espacio editorial, los autores ven un resumen privado de sus propias recetas públicas en una ventana móvil de 30 días: impresiones en listados, aperturas, guardados, compartidos, inicios del modo cocina, pasos completados y clics desde recetas relacionadas o perfiles de autor. También se muestran aperturas y guardados por receta.
- Los datos de autor se agregan por receta y se consultan en el momento de cargar el espacio editorial; no se crea un perfil de seguimiento individual ni se divulgan métricas ajenas.
- El resumen excluye borradores, recetas retiradas, y recetas cuya visibilidad esté oculta por moderación. Las métricas no representan una puntuación de calidad y no deben usarse como ranking automático.

Las tasas se calculan sobre eventos, no sobre perfiles persistentes.

## Retención

Los eventos en bruto se conservan durante 90 días por defecto. La limpieza se ejecuta con:

\`php bin/console product-analytics:prune --days=90\`

No existe una tabla de perfiles analíticos persistentes ni una agregación con identidad individual.

## Privacidad

La analítica de producto queda separada de logs operativos. No se registran secretos ni datos personales innecesarios.

Al eliminar una cuenta, los eventos vinculados a su UUID pasan a \`actor_type=anonymous\` y \`user_id=NULL\`; así se preservan métricas agregadas sin conservar la identidad de la persona.

## Rendimiento

El script del navegador es propio y pequeño, no bloquea la carga y usa \`sendBeacon\`/fetch con \`keepalive\` para impresiones, navegación, compartidos y acciones del modo cocina. El cambio de favorito registra el evento en el servidor tras persistir la mutación, con manejo *best-effort*: un fallo de analítica se registra sin invalidar el cambio del usuario.

El endpoint tiene rate limiting específico y un límite de payload de 8 KiB.
La consulta de engagement por autor usa un índice parcial por id de receta extraído de `properties` y fecha del evento, limitado a los eventos que alimentan el informe. La ventana de consulta se mantiene acotada a 30 días y la retención general continúa siendo de 90 días.
Las nuevas señales de descubrimiento reutilizan el índice parcial y siguen la retención común de 90 días.
