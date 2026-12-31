# Política de ranking y recomendaciones

## Objetivo

Fartura usa una política de ranking determinista y explicable antes de introducir modelos estadísticos. La misma abstracción de aplicación puede utilizarse desde búsqueda, homepage, recetas relacionadas, colecciones y futuros feeds personalizados.

La política no forma parte del dominio de recetas. Se mantiene en el módulo Discovery para evitar que cada superficie implemente sus propios desempates y para permitir sustituir el scorer sin cambiar contratos de dominio o de HTTP.

## Filtros duros

La disponibilidad no es una señal de ranking. Antes de puntuar una receta se exige:

- receta sin borrado lógico (`deleted_at IS NULL`);
- slug actual y público;
- localización publicada;
- versión publicada;
- ausencia de moderación global con visibilidad hidden.

Una receta que no cumple estos filtros no entra en el conjunto de candidatos y, por tanto, no puede reaparecer por un score alto.

## Señales v1

Todas las señales se normalizan a [0, 1].

| Señal | Normalización v1 |
| --- | --- |
| text_relevance | coincidencia exacta 1.0, prefijo 0.9, coincidencia en título 0.75, descripción 0.40 |
| locale_match | 1.0 para el locale de interfaz, 0.0 en otro caso |
| quality | 45% completitud estructural + 55% valoración media normalizada |
| freshness | decae linealmente durante aproximadamente un año y se acota a [0,1] |
| popularity | número de valoraciones, con saturación en 20 |
| favorites | número de favoritos, con saturación en 20 |
| exploration | `1 / (1 + número de valoraciones)` para elevar recetas poco exploradas |
| publication_order | posición exacta dentro del conjunto candidato ordenado por publicación; se usa en `homepage_latest` |
| interaction | reservado para analítica de comportamiento; no se informa todavía |
| taxonomy_relation | reservado para relaciones taxonómicas explícitas; no se informa todavía |
| context | reservado para contexto de navegación; no se informa todavía |

Las señales no disponibles no aportan cero: se excluye su peso del denominador y el score restante se renormaliza. Así una superficie puede adoptar señales nuevas sin penalizar a los candidatos mientras el proveedor de datos todavía no exista.

## Perfiles

- Search: texto primero; locale, calidad, popularidad, favoritos y actualidad actúan como factores ponderados.
- Homepage latest: actualidad y calidad primero, con pequeñas correcciones por popularidad, favoritos y locale.
- Homepage top-rated: valoración/calidad como señal principal y volumen de valoraciones como apoyo.
- Homepage different: busca variedad excluyendo primero lo que ya ocupa las secciones principales; después prioriza baja exploración, actualidad y calidad.
- Related: reserva peso para taxonomía y contexto. En v1, al no disponer aún de esas señales, el peso restante se renormaliza entre calidad, popularidad, actualidad y locale.

Todos los empates se resuelven por tieBreaker y, finalmente, por id, lo que hace el resultado reproducible.

## Arquitectura

RankingPolicy es el contrato que consumen los casos de uso. DeterministicRankingPolicy es la implementación v1. Un modelo futuro puede implementar el mismo contrato y sustituirse mediante inyección de servicios sin cambiar el contrato de búsqueda, homepage o recetas.

Los casos de uso solo entregan candidatos y señales. Los adaptadores de persistencia son responsables de obtener esas señales a partir de sus datos disponibles.

## Escalabilidad

Los listados no cargan agregados completos de Recipe. Las consultas construyen proyecciones ligeras y forman un conjunto candidato acotado con ventanas de actualidad, calidad, favoritos y baja popularidad. Sobre ese conjunto se aplica la política común.

El tamaño de la ventana está centralizado en la consulta para permitir evolucionar hacia índices dedicados o motores de búsqueda sin cambiar el contrato de ranking.

## Evolución con analítica

Las señales de interacción y contexto pueden incorporarse mediante nuevos proveedores de señales sin modificar RankingCandidate ni las superficies consumidoras. Los eventos de analítica deben alimentar esas señales respetando las reglas de privacidad existentes.

Las colecciones y los futuros feeds personalizados deben consumir la misma política, cambiando el proveedor de candidatos y el perfil, no duplicando el algoritmo.

## Valoraciones independientes

La media y el volumen de valoraciones proceden de `recipe_rating`: una puntuación editable por usuario y receta, sin depender de si existe comentario escrito ni de la configuración de opiniones. Inicio, Explorar, relacionadas y búsqueda comparten esa fuente; la revisión de caché se invalida transaccionalmente cuando cambia una valoración. La migración conserva todas las opiniones anteriores y selecciona la última puntuación previamente visible por usuario y receta (orden estable por fecha e identificador), sin rescatar las ocultas o rechazadas. Las valoraciones de recetas no públicas no aparecen en los recorridos públicos.
