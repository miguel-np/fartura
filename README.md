# Fartura

Plataforma profesional de recetas, gastronomía y cocina.

Fartura es un monolito modular Symfony orientado a seguridad, SEO, accesibilidad, rendimiento y evolución controlada del dominio.

## Estado

La base funcional del MVP está implementada. Las P0 de integridad, runtime compartido y procedimiento de despliegue ya están fusionadas. El CI/CD de producción ya valida la imagen y el stack; siguen pendientes la protección administrativa de `main`, observabilidad/restore y object storage antes del primer release operativo.

## Stack

- Symfony 7.4 LTS / PHP 8.3+
- PostgreSQL
- Redis
- Symfony Messenger
- Twig + mejora progresiva; Symfony UX/Stimulus cuando una interacción lo justifique
- Object storage + CDN
- PHPUnit, PHPStan, PHP-CS-Fixer, Deptrac y Playwright para pruebas de navegador
- GitHub Actions

## Módulos

Recipe, Ingredient, Taxonomy, User, Editorial, Media, Search, Review, Collection, ShoppingList, Seo, Audit y Shared.

## Arranque

```bash
cp .env.example .env.local
composer install
docker compose up -d
php bin/console about
php bin/phpunit
```

## Calidad

```bash
composer validate --strict
composer audit
vendor/bin/php-cs-fixer fix --dry-run --diff
vendor/bin/phpstan analyse
vendor/bin/phpunit
vendor/bin/deptrac analyse --config-file=deptrac.yaml
```

Consulta `AGENTS.md` y `docs/` antes de modificar el proyecto. El contrato HTTP de la API está documentado en `docs/api-contracts.md`.

## Producción

El primer entorno productivo se despliega en un VPS mediante Docker Compose:

- Caddy termina HTTPS y es el único servicio publicado a Internet.
- PHP-FPM y el worker Messenger son procesos separados.
- PostgreSQL y Redis permanecen en la red interna.
- `/health/live` sirve para liveness y `/health/ready` para readiness.
- Los releases se identifican por commit SHA y tienen rollback de aplicación.
- Las migraciones de base de datos son explícitas y se toma un dump de emergencia antes de ejecutarlas.

El procedimiento real está en `docs/operations.md` y los scripts de release en `ops/`.

La persistencia de media en object storage sigue siendo la dependencia descrita en #8 antes de escalar la capa web a múltiples nodos. El flujo de CI/CD está documentado en docs/ci-cd.md. Las pruebas de navegador y accesibilidad están documentadas en `docs/frontend-testing.md`.

La autenticación incluye verificación de correo y recuperación de contraseña mediante tokens persistidos, hasheados, de un solo uso y con expiración. Para producción configura `MAILER_FROM` y el MTA/agente de correo que PHP utilice para la entrega.
