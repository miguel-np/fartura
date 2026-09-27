# Roadmap

## Completado — Fundación y MVP

- Symfony 7.4 LTS / PHP 8.3+ y Composer reproducible;
- arquitectura modular y reglas Deptrac;
- agregado Recipe versionado con PostgreSQL;
- autenticación, autorización, CSRF, throttling y headers de seguridad;
- CI con Composer audit, lint, PHP-CS-Fixer, PHPStan, PHPUnit y Deptrac;
- SEO técnico de recetas: canonical, Recipe JSON-LD, robots.txt y sitemap;
- flujo editorial de borrador y publicación;
- búsqueda desacoplada mediante puerto y adaptador PostgreSQL;
- registro público con CSRF y política de contraseña;
- internacionalización preparada para español y gallego;
- shell accesible y mobile-first;
- favoritos, colecciones y valoraciones con moderación persistente;
- health check PostgreSQL y runbook operativo;
- guard CI contra referencias runtime de Lumes Galicia;
- validación segura de imágenes y puerto de object storage.

## Pendiente de infraestructura

### P0
- #15: configurar branch protection de main y checks obligatorios en GitHub.

### P1
- #8: activar el adaptador S3 de producción y sincronizar su dependencia en composer.lock.
- #12: conectar backups automáticos del PostgreSQL de producción y ejecutar un restore drill.

## P2

La vertical de comunidad incluida en el MVP está implementada: favoritos, colecciones, valoraciones y moderación.

## Después del MVP

- escalado de cantidades;
- lista de la compra;
- modo cocina;
- temporizadores;
- planificación semanal;
- motor de búsqueda dedicado si las métricas lo justifican;
- CDN completo y workers independientes;
- API pública y personalización.

Las decisiones de infraestructura que dependan de credenciales, cuentas cloud o configuración de GitHub deben completarse en el entorno correspondiente; no se simulan en código.
