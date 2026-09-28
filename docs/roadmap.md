# Roadmap

## Completado — Fundación y MVP funcional

- Symfony 7.4 LTS / PHP 8.3+ y Composer reproducible;
- arquitectura modular y reglas Deptrac;
- agregado Recipe versionado con PostgreSQL;
- autenticación, autorización, CSRF, throttling y headers de seguridad;
- CI con Composer audit, lint, PHP-CS-Fixer, PHPStan, PHPUnit y Deptrac;
- SEO técnico de recetas;
- flujo editorial base de borrador y publicación;
- búsqueda desacoplada mediante puerto y adaptador PostgreSQL;
- registro público e internacionalización base;
- comunidad persistente;
- guard CI contra referencias runtime de Lumes Galicia;
- validación segura de imágenes y puerto de object storage;
- integridad de autoría, unicidad de versión publicada y consultas públicas ligeras;
- runtime compartido Redis + Messenger Doctrine con worker/failure transport.

## P0 — Estabilización de producción

- #15: proteger main y required check de CI; el composer.lock ya está versionado.
- #25: despliegue productivo en VPS con release, rollback y health checks.

## P1 — Infraestructura y hardening

- #8: adaptador de object storage/CDN de producción;
- #12: observabilidad, backups automáticos y restore drill (implementación en PR en curso);
- #28: hardening de seguridad de producción;
- #29: contratos API, DTOs y validación;
- #30: CI/CD y pruebas de producción (implementación en PR en curso);
- #31: SEO, slugs y localización completa.

## Después del MVP

- escalado de cantidades;
- lista de la compra;
- modo cocina;
- temporizadores;
- planificación semanal;
- motor de búsqueda dedicado si las métricas lo justifican;
- CDN completo y workers independientes;
- API pública y personalización.
