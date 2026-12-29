# Analítica de producto

Fartura utiliza una implementación de analítica de producto propia y ligera. No se carga ningún SDK de terceros en las páginas públicas.

## Contrato

El contrato actual es `schema_version=1` y los nombres de evento son finitos y versionables:

| Evento | Propiedades |
| --- | --- |
| `recipe_impression` | `recipe_id`, `surface`, `locale`, opcional `rank` |
| `recipe_opened` | `recipe_id`, `locale` |
| `homepage_recipe_clicked` | `recipe_id`, `surface=home`, `locale`, `rank` |
| `search_started` | `surface`, `locale` |
| `search_no_results` | `surface=search`, `locale`, `result_count=0` |
| `search_result_clicked` | `recipe_id`, `surface=search`, `locale`, `rank` |
| `autocomplete_selected` | `recipe_id`, `surface=search`, `locale`, `rank` |
| `favorite_added` / `favorite_removed` | `recipe_id`, `locale` |
| `review_published` | `recipe_id`, `locale` |
| `related_recipe_clicked` | `recipe_id`, `surface=related`, `locale`, `rank` |
| `author_profile_opened` | `locale`, sin ID del perfil visitado |
| `author_recipe_clicked` | `recipe_id`, `surface=author_profile`, `locale`, `rank` |
| `collection_entered` / `collection_exited` | `locale`, opcional `collection_id` y `surface` |
| `recipe_shared` | `recipe_id`, `locale` |
| `cooking_mode_started` / `cooking_mode_exited` | `recipe_id`, `locale` |
| `cooking_step_completed` | `recipe_id`, `locale`, `step_number` |

Los eventos se envían a `POST /api/analytics/events`.
Los perfiles públicos de autor se muestran en `/es/autores/{authorId}` y `/gl/autores/{authorId}` cuando el perfil está disponible. Las aperturas de perfil se cuentan de forma agregada por idioma sin almacenar el ID del perfil visitado ni un historial de visitas por autor. Los clics de continuación se aceptan para `surface=author_profile` y se agregan como eventos, no como usuarios únicos.

## Sesiones y usuarios

Las sesiones anónimas se correlacionan mediante un HMAC del identificador de sesión de Symfony usando el secreto de aplicación. La base de datos nunca recibe el identificador de sesión en claro.

Cuando el usuario está autenticado se conserva únicamente su UUID interno. No se almacenan email, nombre público, dirección IP, user-agent, URL completa, referer ni texto libre de búsqueda.

## Cardinalidad y minimización

El servidor valida y normaliza todas las propiedades. Los identificadores están limitados a UUID, `surface` y `locale` usan enumeraciones, y `rank`, `result_count` y `step_number` tienen límites numéricos.

Las búsquedas no almacenan el texto consultado. Los eventos de búsqueda sin resultados permiten medir frecuencia y tasa de no-resultados sin crear un perfil de términos asociado a una persona.

## Métricas

### Informe global

`php bin/console product-analytics:report --days=7` calcula métricas agregadas sobre los eventos del periodo:

- sesiones;
- búsquedas iniciadas, búsquedas sin resultados y tasa de no-resultados;
- impresiones, aperturas y tasa de apertura de recetas;
- impresiones y CTR de resultados de búsqueda y recetas de portada;
- favoritos añadidos y tasa de guardado;
- aperturas de perfiles de autor y clics desde el perfil hacia recetas. Son recuentos de eventos, no usuarios únicos ni una conversión atribuida a cada autor.

### Feedback privado para autores

En el espacio editorial, cada autor ve actividad agregada de sus recetas públicas en una ventana móvil de 30 días: impresiones en listados, aperturas, guardados, compartidos, inicios del modo cocina, pasos completados, clics desde recetas relacionadas y clics desde perfiles de autor. También se muestran aperturas y guardados por receta.

Los datos se filtran en backend por autor y por recetas publicadas, no retiradas ni ocultas por moderación. No se divulgan métricas de terceros ni se crea un perfil persistente de seguimiento por autor. Las métricas distinguen exposición de señales de utilidad; no son una puntuación de calidad y no deben usarse como ranking automático.

Las tasas se calculan sobre eventos, no sobre perfiles persistentes. Las aperturas del perfil no incluyen el ID del perfil consultado, por lo que no se presenta una tasa de conversión perfil → receta potencialmente engañosa.

## Retención

La política de retención de los eventos brutos es de 90 días. El comando aplica esa política cuando se ejecuta; la planificación y verificación de su ejecución corresponden a operaciones:

`php bin/console product-analytics:prune --days=90`

El comando fija una fecha de corte y elimina primero los eventos más antiguos en lotes de hasta 1.000 filas. Cada lote se confirma por separado. Tras una interrupción se puede repetir el comando para continuar la limpieza. El contador recoge los eventos eliminados en esa ejecución.

No existe una tabla de perfiles analíticos persistentes ni una agregación con identidad individual.

## Privacidad

La analítica de producto queda separada de logs operativos. No se registran secretos ni datos personales innecesarios.

Al eliminar una cuenta, los eventos vinculados a su UUID pasan a `actor_type=anonymous` y `user_id=NULL`; así se preservan las métricas agregadas sin el vínculo directo a la cuenta. El hash de sesión sigue siendo pseudónimo y está sujeto a la misma política de retención.

## Rendimiento

El script del navegador es propio y pequeño, no bloquea la carga y usa `sendBeacon`/fetch con `keepalive` para impresiones, navegación, compartidos y acciones del modo cocina. El cambio de favorito registra el evento en el servidor tras persistir la mutación, con manejo *best-effort*: un fallo de analítica se registra sin invalidar el cambio del usuario.

El endpoint tiene rate limiting específico y un límite de payload de 8 KiB.
La consulta de engagement por autor usa un índice parcial por id de receta extraído de `properties` y fecha del evento, limitado a los eventos que alimentan el informe. La ventana de consulta se mantiene acotada a 30 días y la retención general continúa siendo de 90 días.
Las nuevas señales de descubrimiento reutilizan el índice parcial y siguen la retención común de 90 días.
