# Roadmap

> Estado revisado el 2026-10-07. Las Issues enlazadas se mantienen como trazabilidad del trabajo del repositorio.

## Completado — Fundación y MVP

La primera capa técnica está consolidada:

- monolito modular Symfony 7.4 LTS / PHP 8.5.14;
- agregado Recipe versionado y persistencia PostgreSQL;
- autenticación, autorización, CSRF, throttling y headers de seguridad;
- 2FA administrativo, recuperación de contraseña y verificación de correo;
- SEO técnico, slugs y localización base;
- comunidad persistente, colecciones, favoritos, opiniones y moderación;
- object storage S3-compatible con pipeline de media asíncrono;
- runtime compartido con Redis y Symfony Messenger;
- CI/CD de producción, build de imagen, smoke tests y Trivy;
- backups locales, restore drill, health checks y monitorización operativa;
- sistema de diseño y mejoras premium de experiencia;
- perfil, favoritos, colecciones, comunidad, responsive y accesibilidad de producto.

## Prioridad actual — Producto

### P0 — Discovery y experiencia de receta

- **#139** — Refinar navegación, discovery y arquitectura de información.
- **#140** — Rediseñar la experiencia de receta y crear un modo cocina premium.

### P1 — Descubrimiento y evolución técnica

- **#124** — Instrumentar analítica de producto y funnel de descubrimiento.
- **#125** — Diseñar ranking y recomendaciones evolucionables.
- **#126** — Endurecer Messenger con idempotencia y recuperación segura.
- **#127** — Crear pruebas de carga y presupuestos de capacidad.

## Prioridad actual — Operaciones reales

- **#87** — Validar y ejecutar el despliegue real en producción.
- **#89** — Implementar backup remoto y probar recuperación completa.
- **#92** — Validar storage/media de producción y alinear la documentación operativa.

Estas tareas distinguen claramente entre **infraestructura preparada en código** y **validación real de un entorno productivo**.

## Siguiente evolución

Tras estabilizar las prioridades anteriores:

- escalado de cantidades y planificación;
- búsqueda dedicada si las métricas justifican el coste;
- CDN y procesamiento distribuido cuando exista necesidad real;
- API pública versionada;
- personalización basada en señales de producto explicables;
- hardening adicional guiado por métricas y amenazas observadas.

## Regla de evolución

El roadmap describe resultados y prioridades, no una lista exhaustiva de implementación. El detalle técnico y los criterios de aceptación viven en sus Issues y ADRs.
