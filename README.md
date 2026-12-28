# Fartura

Fartura es una plataforma de recetas y gastronomía. Permite buscar recetas en español y gallego, consultar perfiles públicos de autor, seguir recetas en modo cocina y guardar favoritos en colecciones. El espacio editorial permite crear, traducir y publicar recetas versionadas, y consultar métricas privadas de actividad.

## Arranque local

Necesitas PHP 8.3 o posterior, Composer 2, Make y Docker Compose v2. Configura `.env.local` según la [guía de desarrollo](docs/development.md#arranque) y ejecuta estos comandos desde la raíz:

```bash
make setup
make about
php -S 127.0.0.1:8000 -t public public/index.php
```

Abre `http://127.0.0.1:8000/es`. Docker Compose arranca PostgreSQL y Redis. PHP se ejecuta en el host. La [guía de desarrollo](docs/development.md) detalla las extensiones de PHP y la configuración para habilitar las imágenes.

## Arquitectura

Monolito modular con Symfony 7.4 LTS, PostgreSQL 17 y Redis 7. La interfaz se renderiza con Twig y usa AssetMapper y Stimulus para la mejora progresiva. Messenger procesa tareas asíncronas sobre PostgreSQL y el almacenamiento de imágenes usa una API compatible con S3.

Módulos definidos en [Deptrac](deptrac.yaml):

| Área | Módulos |
| --- | --- |
| Catálogo y publicación | `Recipe`, `Ingredient`, `Taxonomy`, `Editorial`, `Media` |
| Descubrimiento | `Search`, `Discovery`, `Seo`, `Analytics` |
| Cuenta y comunidad | `User`, `Review`, `Collection`, `ShoppingList`, `Privacy` |
| Infraestructura transversal | `Audit`, `Shared` |

## Verificación y despliegue

Ejecuta `make ci` para los controles locales de PHP con PostgreSQL y Redis. El [flujo de CI](docs/ci-cd.md) añade pruebas de navegador, un ensayo de restauración y comprobaciones de la imagen y del entorno de producción.

El [despliegue en VPS](docs/operations.md) usa Docker Compose, con Caddy como entrada HTTPS y PHP-FPM y Messenger como procesos separados. El [roadmap](docs/roadmap.md) recoge la evidencia pendiente de CI, staging y producción, incluida la primera validación del despliegue.

## Documentación

- [Índice de documentación](docs/README.md)
- [Desarrollo y comandos](docs/development.md)
- [Contribuir](CONTRIBUTING.md)
- [Reporte responsable de vulnerabilidades](.github/SECURITY.md)
