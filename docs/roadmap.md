# Roadmap

El roadmap describe resultados y prioridades. Los criterios de aceptación y el estado de cada incidencia se mantienen en [GitHub](https://github.com/miguel-np/fartura/issues).

## Implementado en el repositorio

- Catálogo de recetas versionadas, localizaciones, slugs históricos, sitemap dinámico y perfiles públicos de autor.
- Navegación, búsqueda, descubrimiento y [modo cocina](ux-guidelines.md#modo-cocina).
- [Ranking](ranking.md) y [analítica de producto](product-analytics.md) con informes agregados y métricas privadas de autor.
- Autenticación, verificación de correo, recuperación de contraseña, 2FA administrativo, favoritos, colecciones, opiniones y moderación.
- Procesamiento asíncrono de imágenes y correo, con [idempotencia y recuperación en Messenger](messenger-idempotency.md).
- [CI/CD](ci-cd.md) con controles obligatorios de calidad, dependencias, seguridad, navegador, migraciones y restauración en entornos aislados.
- Procedimientos de despliegue y rollback, copias de PostgreSQL, recuperación, observabilidad y escenarios de carga.

Estos resultados reflejan capacidades del código, no una certificación de la experiencia completa ni un despliegue en producción.

## Prioridades de producto

| Seguimiento | Resultado buscado |
| --- | --- |
| [#287](https://github.com/miguel-np/fartura/issues/287) · Visibilidad | Consolidar las reglas de acceso público de recetas entre módulos. |
| [#286](https://github.com/miguel-np/fartura/issues/286) · Colecciones | Alinear recuentos con las recetas realmente visibles. |
| [#187](https://github.com/miguel-np/fartura/issues/187) · Experiencia de usuario | Unificar la experiencia visual y editorial y validar accesibilidad, estados, navegación y responsive. |
| [#127](https://github.com/miguel-np/fartura/issues/127) · Capacidad | Medir escenarios representativos y fijar presupuestos de rendimiento. |
| [#237](https://github.com/miguel-np/fartura/issues/237) · Evaluación de clasificación | Investigar su utilidad, privacidad y compatibilidad antes de incorporar servicios externos. |

La seguridad, la privacidad y la integridad del contenido forman parte de cualquier cambio de producto, y se priorizan sobre funcionalidades adicionales.

## Validación en infraestructura

Las siguientes actividades requieren un entorno representativo o productivo y autorización específica. Se ejecutarán una vez estabilizado el producto.

| Seguimiento | Objetivo |
| --- | --- |
| [#87](https://github.com/miguel-np/fartura/issues/87) · Producción | Primer despliegue verificable en el VPS con HTTPS, migraciones, comprobaciones tras el arranque y recuperación. |
| [#89](https://github.com/miguel-np/fartura/issues/89) · Recuperación | Configurar destino remoto, recuperar una copia en un entorno limpio y medir RPO y RTO. |
| [#92](https://github.com/miguel-np/fartura/issues/92) · Imágenes | Comprobar la privacidad del almacenamiento, las variantes y el procedimiento de recuperación. |
| [#235](https://github.com/miguel-np/fartura/issues/235) · Observabilidad | Verificar funcionamiento y recepción de alertas en staging. |

Los controles automatizados están definidos en [CI/CD](ci-cd.md). Superarlos no sustituye la validación del VPS, de las credenciales, del almacenamiento real ni de una restauración completa.

## Evolución

El escalado de cantidades, la planificación, la API pública y la personalización explicable son líneas de evolución. Los cambios de infraestructura para búsqueda, CDN o procesamiento distribuido se valoran con mediciones de capacidad, necesidades de producto y costes reales.
