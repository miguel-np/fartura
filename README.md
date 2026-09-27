# Fartura

Plataforma profesional de recetas, gastronomía y cocina.

Fartura es un monolito modular Symfony orientado a seguridad, SEO, accesibilidad, rendimiento y evolución controlada del dominio.

## Estado

Esta primera fase establece la base técnica y de gobierno. La implementación funcional está trazada en las Issues P0/P1/P2.

## Stack

- Symfony 7.4 LTS / PHP 8.3+
- PostgreSQL
- Redis
- Symfony Messenger
- Twig + Symfony UX
- Object storage + CDN
- PHPUnit, PHPStan, PHP-CS-Fixer y Deptrac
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

Consulta `AGENTS.md` y `docs/` antes de modificar el proyecto.
