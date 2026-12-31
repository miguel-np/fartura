# Fartura

Fartura es una plataforma de recetas y gastronomía en español y gallego. Permite descubrir recetas, consultar perfiles públicos de autor, cocinar paso a paso, guardar favoritos y organizarlos en colecciones. Una única cuenta autora designada puede crear, traducir, editar y publicar sus recetas versionadas, y consultar métricas privadas de actividad. Las demás cuentas participan en la comunidad sin permisos de escritura editorial.

## Derechos de uso del código

El repositorio es visible públicamente, pero el código propio de Fartura es **propietario**, no código abierto. Consulta el [aviso de derechos](LICENSE) y el [inventario de licencias de terceros](docs/third-party-licenses.md). Las condiciones de GitHub para repositorios públicos y las licencias independientes de terceros siguen siendo aplicables.

## Arranque local

Requiere PHP 8.5.14, Composer 2.11.4, Make y Docker Engine en Linux AMD64 o ARM64. Las herramientas de contenedores y sus escáneres se preparan en el propio proyecto; no hay que instalar un Compose global. Consulta los [requisitos de desarrollo](docs/development.md#requisitos).

Desde la raíz del repositorio:

```bash
make env
php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
```

Guarda el valor generado como `APP_SECRET` en `.env.local` sin sobrescribir una clave local existente. Completa la configuración según la [guía de desarrollo](docs/development.md#arranque) y ejecuta:

```bash
make setup
make about
php -S 127.0.0.1:8000 -t public public/index.php
```

Abre <http://127.0.0.1:8000/es>. Los servicios PostgreSQL y Redis se ejecutan en contenedores; PHP se ejecuta en el host. Para enviar correo o procesar imágenes, configura los servicios necesarios y arranca `make worker` en otra terminal. No se requieren credenciales reales para explorar las vistas públicas ni para ejecutar las comprobaciones aisladas.

## Arquitectura

Monolito modular con Symfony 7.4 LTS, PostgreSQL 17.12 y Redis 7.4.12. La interfaz utiliza Twig, AssetMapper y Stimulus para la mejora progresiva. Messenger procesa tareas asíncronas sobre PostgreSQL; el almacenamiento de imágenes es compatible con S3.

| Área | Módulos |
| --- | --- |
| Catálogo y publicación | `Recipe`, `Ingredient`, `Taxonomy`, `Editorial`, `Media` |
| Descubrimiento | `Search`, `Discovery`, `Seo`, `Analytics` |
| Cuenta y comunidad | `User`, `Review`, `Collection`, `ShoppingList`, `Privacy` |
| Infraestructura transversal | `Audit`, `Shared` |

La estructura de dependencias entre módulos se define en [Deptrac](deptrac.yaml). `ShoppingList` es un límite de módulo reservado para evolución futura, no una función de listas de la compra disponible. La [política de versiones](docs/development.md#política-de-versiones) establece las referencias verificadas y el criterio de actualización.

## Calidad y estado del proyecto

`make ci` ejecuta los controles locales de PHP y base de datos. El [CI de GitHub](docs/ci-cd.md) exige además controles frontend, de arquitectura, seguridad, restauración aislada, pruebas de navegador y verificación de imágenes. Los cambios se integran únicamente cuando el control obligatorio `quality` pasa.

La primera validación de Fartura se hará con Sites. El [roadmap](docs/roadmap.md) recoge las prioridades del producto y las comprobaciones pendientes.

## Documentación

- [Índice de documentación](docs/README.md)
- [Desarrollo y comandos](docs/development.md)
- [Arquitectura y contratos HTTP](docs/architecture.md)
- [Seguridad y privacidad](docs/security.md)
- [Integración continua](docs/ci-cd.md) y [operaciones](docs/operations.md)
- [Contribuir](CONTRIBUTING.md) y [reglas para agentes](AGENTS.md)
- [Reporte responsable de vulnerabilidades](.github/SECURITY.md)
