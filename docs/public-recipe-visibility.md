# Contrato de visibilidad pública de recetas

El componente SQL compartido `PublicRecipeReadRelation` es la única definición común para enumerar recetas públicas: exige una receta no retirada ni moderada como oculta, una versión publicada que pertenezca a esa receta, y una localización publicada vinculada a un slug vigente y público del mismo idioma. No se convierte en un servicio externo ni en una caché. Se conserva la autorización editorial por separado.

## Inventario y diferencias intencionales

| Superficie | Implementación | Contrato específico |
| --- | --- | --- |
| URL, traducciones SEO y sitemap | `DoctrineRecipeLocalizationRepository` | Conserva la identidad del slug y el idioma explícito; los slugs históricos siguen reservados. Un slug oculto no redirige silenciosamente a otra receta. |
| Portada y relacionados | `DoctrineHomeDiscoveryQuery` | Prefiere la localización elegible del idioma de interfaz; una alternativa pública sigue disponible si la preferida no lo está. Ranking y ventanas independientes. |
| Búsqueda y autocompletado | `PostgresRecipeSearch` | Evalúa coincidencia textual y preferencia de idioma antes de limitar; autocompletado usa el mismo contrato con seis candidatos. |
| Perfil público de autor | `DoctrinePublicAuthorRecipesQuery` | Recuento de recetas distintas y página de una localización por receta; mantiene límites y desplazamiento. |
| Favoritos, colecciones y opiniones personales | Puertos de lectura de `Review` | Conserva pertenencia y permisos del propietario; la elegibilidad solo determina los elementos de receta que se muestran y cuentan como públicos. |
| Fragmentos públicos de comunidad | `PublicRecipeReadAccess` | Verifica visibilidad antes de mostrar opiniones y otras interacciones públicas, además de las reglas propias de moderación. |
| Portada de imagen | `DoctrinePublicRecipeCoverQuery` | El acceso público a la portada requiere la misma receta elegible y una relación de medio autorizada; no confiere acceso editorial. |
| Analítica de autor | `DoctrineAuthorEngagementReadRepository` | Utiliza la misma elegibilidad al agregar recetas del autor y no multiplica eventos por traducciones. Los eventos históricos no se borran por quedar fuera del resumen. |

La retirada y la moderación se reflejan en la siguiente lectura SQL tras confirmarse el cambio. El acceso autorizado al borrador, al historial editorial o a los propios medios no equivale a visibilidad pública.

## Verificación y planes representativos

Las pruebas funcionales y de integración cubren borrador, publicación, retirada, moderación, localizaciones o slugs no disponibles, idiomas y versiones incompatibles; también prueban que se conserva el acceso editorial y la reserva de slugs históricos. Las consultas de listado ejecutan SQL agregado y paginado, no una consulta por cada tarjeta.

En una base descartable de PostgreSQL 17 con 10.000 recetas sintéticas, 18.000 versiones (incluidos estados históricos), 11.000 localizaciones y casos retirados/ocultos, se ejecutaron los planes `EXPLAIN (ANALYZE, BUFFERS)` del contrato compartido. Ejecuciones aisladas orientativas:

| Consulta | Resultado | Tiempo SQL observado |
| --- | --- | ---: |
| Búsqueda textual | 20 filas | 328 ms |
| Autocompletado | 6 filas | 255 ms |
| Perfil de autor, primera página | 20 filas | 427 ms |
| Perfil de autor, segunda página | 20 filas, sin IDs repetidos de la primera | 178 ms |
| Recuento del autor | 9.799 recetas públicas distintas | 310 ms |

Los planes utilizaron las claves de recetas, versiones publicadas y moderación, más escaneos agregados donde correspondía. No son mediciones de capacidad HTTP, concurrente ni de producción: deben contrastarse con el trabajo de rendimiento de #127. El objetivo aquí es preservar elegibilidad, cardinalidad y paginación. No se cambia el ranking para obtener una cifra de latencia artificialmente inferior.
