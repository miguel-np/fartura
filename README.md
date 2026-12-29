# Fartura

Plataforma profesional de recetas, gastronomía y cocina.

Fartura es un monolito modular Symfony orientado a seguridad, SEO, accesibilidad, rendimiento y evolución controlada del dominio.

## Estado actual

La base funcional del MVP, el runtime compartido, el hardening inicial, el pipeline CI/CD y la preparación del despliegue por release están implementados en main.

La validación operativa que todavía depende de infraestructura real se mantiene explícitamente separada del código:

- **#87** valida el primer despliegue real en producción.
- **#89** completa la copia remota de backups y la recuperación ante pérdida del VPS.
- **#92** verifica de extremo a extremo el storage/media de producción y la coherencia operativa.

La evolución de producto actual se concentra en discovery y analítica, recomendaciones, resiliencia de Messenger, capacidad y la nueva experiencia premium de navegación y receta.

## Stack

- Symfony 7.4 LTS / PHP 8.5.14
- PostgreSQL 17.12 y Redis 7.4.12 (imágenes endurecidas)
- Caddy 2.11.9 y AWS CLI 2.44.9 (copias remotas opcionales)
- Symfony Messenger con transporte Doctrine
- Twig + progressive enhancement; Symfony UX/Stimulus cuando una interacción lo justifique
- Object storage S3-compatible; producción preparada para Cloudflare R2
- PHPUnit, PHPStan, PHP-CS-Fixer, Deptrac y Playwright
- Docker Compose
- GitHub Actions

## Módulos

Recipe, Ingredient, Taxonomy, User, Editorial, Media, Search, Review, Collection, ShoppingList, Seo, Audit y Shared.

## Arranque

Para una instalación local reproducible:

~~~
make setup
~~~

Para comprobar manualmente una instalación ya preparada:

~~~
php bin/console about
vendor/bin/phpunit
~~~

La configuración local parte de .env.example. Los secretos y credenciales reales deben permanecer fuera de Git.

## Calidad

El quality gate recomendado es:

~~~
make ci
~~~

También puedes ejecutar los controles individualmente:

~~~
composer validate --strict
composer audit
vendor/bin/php-cs-fixer fix --dry-run --diff
vendor/bin/phpstan analyse
vendor/bin/phpunit
vendor/bin/deptrac analyse --config-file=deptrac.yaml
~~~

Consulta AGENTS.md y CONTRIBUTING.md antes de modificar el proyecto.

## Documentación

- [Guía para agentes](AGENTS.md)
- [Contribución](CONTRIBUTING.md)
- [Índice de documentación](docs/README.md)
- [Arquitectura](docs/architecture.md)
- [Desarrollo](docs/development.md)
- [Calidad y testing](docs/quality.md)
- [CI/CD](docs/ci-cd.md)
- [Operaciones](docs/operations.md)
- [Seguridad](docs/security.md)
- [Privacidad y ciclo de vida](docs/privacy-data-lifecycle.md)
- [Roadmap](docs/roadmap.md)
- [Contratos HTTP](docs/api-contracts.md)

## Producción

El runtime productivo usa Docker Compose en un VPS:

- Caddy termina HTTPS y es el único servicio publicado a Internet.
- PHP-FPM y el worker de Messenger son procesos separados.
- PostgreSQL y Redis permanecen en la red interna.
- /health/live sirve para liveness y /health/ready para readiness.
- Los releases se identifican por commit SHA.
- Las migraciones son explícitas y se toma un dump de emergencia antes de ejecutarlas.
- El rollback de aplicación no revierte el esquema PostgreSQL ni puede arrancar imágenes antiguas no verificadas.

El procedimiento operativo real está en docs/operations.md y docs/recovery.md; los scripts viven en ops/.

El pipeline CI/CD valida el artefacto productivo, el stack completo y los smoke tests antes de que un commit pueda seguir el flujo de despliegue. El pipeline no implica que exista ya un despliegue real: esa comprobación pertenece a #87.

Las pruebas de navegador y accesibilidad están documentadas en docs/frontend-testing.md.

La autenticación incluye verificación de correo, recuperación de contraseña, revocación de sesiones y 2FA para cuentas administrativas. La entrega de correo se configura mediante variables externas y no se versionan credenciales.
