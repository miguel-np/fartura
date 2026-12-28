# Roadmap

Revisión del 28 de diciembre de 2026 sobre `main` en el commit `0df2475`. Los estados de seguimiento se mantienen en GitHub.

## Implementado

- Catálogo de recetas versionadas con localizaciones, slugs históricos, sitemap dinámico y perfiles públicos de autor.
- Navegación, búsqueda y descubrimiento de recetas, [modo cocina](ux-guidelines.md#modo-cocina) y [política de ranking](ranking.md). [#139](https://github.com/miguel-np/fartura/issues/139) · [#140](https://github.com/miguel-np/fartura/issues/140) · [#125](https://github.com/miguel-np/fartura/issues/125)
- [Analítica de producto](product-analytics.md) con informes agregados y métricas privadas de actividad para autores. [PR #124](https://github.com/miguel-np/fartura/pull/124)
- Cuentas, autenticación, verificación de correo, recuperación de contraseña, 2FA administrativo, favoritos, colecciones, opiniones y moderación.
- Procesamiento asíncrono de imágenes y correo, con [idempotencia y recuperación en Messenger](messenger-idempotency.md). [#126](https://github.com/miguel-np/fartura/issues/126)
- Scripts de despliegue y rollback, copias de PostgreSQL locales y remotas, restauración aislada, monitorización y escenarios de carga.

## Validación automatizada y producto

| Seguimiento | Estado |
| --- | --- |
| [#289](https://github.com/miguel-np/fartura/issues/289) · CI de `main` | El flujo declara los controles de PHP, navegador e imagen. La ejecución consultada para el SHA de referencia terminó en fallo sin pasos ejecutados en `quality`. [Ejecución de CI](https://github.com/miguel-np/fartura/actions/runs/38293363048) |
| [#246](https://github.com/miguel-np/fartura/issues/246) · Borrado lógico | Los filtros y las pruebas funcionales ya están integrados. Queda por acreditar la ejecución de las pruebas sobre búsqueda, portada, sitemap y comunidad. [PR #260](https://github.com/miguel-np/fartura/pull/260) |
| [#286](https://github.com/miguel-np/fartura/issues/286) y [#287](https://github.com/miguel-np/fartura/issues/287) · Visibilidad | Alinear el recuento y el detalle de colecciones y consolidar las reglas de visibilidad entre módulos. |
| [#187](https://github.com/miguel-np/fartura/issues/187) · Auditoría UX/UI | Revisar capturas, accesibilidad y recorridos con el [procedimiento de auditoría](ux-audit-runbook.md). |

## Validación en infraestructura

| Seguimiento | Evidencia pendiente |
| --- | --- |
| [#87](https://github.com/miguel-np/fartura/issues/87) · Producción | Primer despliegue verificable en el VPS, con HTTPS, migración, comprobaciones tras el arranque y rollback de aplicación. |
| [#89](https://github.com/miguel-np/fartura/issues/89) · Recuperación | Configurar el destino remoto, recuperar una copia en un entorno limpio y medir RPO y RTO. |
| [#92](https://github.com/miguel-np/fartura/issues/92) · Imágenes | Verificar privacidad del bucket, escritura y lectura, procesamiento de variantes y recuperación. |
| [#127](https://github.com/miguel-np/fartura/issues/127) · Capacidad | Ejecutar los escenarios k6 en un entorno representativo y revisar los presupuestos con datos del servidor. |
| [#235](https://github.com/miguel-np/fartura/issues/235) · Observabilidad | Ejecutar la comprobación de staging y verificar la recepción de alertas. |

## Evolución

El escalado de cantidades, la planificación, la API pública y la personalización explicable son líneas de evolución. Los cambios de infraestructura para búsqueda, CDN o procesamiento distribuido se valoran con métricas de capacidad y uso.
