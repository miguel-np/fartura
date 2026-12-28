# Desarrollo local

## Requisitos

- PHP 8.3 o posterior y Composer 2 en el host. Usa `.php-version` como referencia para la versión de CI.
- Extensiones PHP requeridas por Composer y por el entorno local, entre ellas `gd`, `intl`, `mbstring`, `pdo_pgsql`, `redis` y `sodium`.
- Make, Docker Engine y Docker Compose v2. [Compose de desarrollo](../compose.yaml) publica PostgreSQL y Redis en loopback.
- Node.js 22 y npm para las comprobaciones CSS y las [pruebas de navegador](frontend-testing.md).

## Arranque

```bash
make env
php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
```

Guarda el valor generado como `APP_SECRET` en `.env.local`. `make env` crea ese archivo desde [`.env.example`](../.env.example) cuando aún no existe. Mantén las credenciales locales fuera de Git. Configura los valores `AWS_*` para usar la subida de imágenes en desarrollo.

```bash
make setup
make about
php -S 127.0.0.1:8000 -t public public/index.php
```

Visita `http://127.0.0.1:8000/es`. `make setup` instala las dependencias y los recursos de Importmap, inicia PostgreSQL y Redis y aplica las migraciones. Verifica las extensiones PHP instaladas con `composer check-platform-reqs`. Para procesar imágenes y correo encolado, ejecuta `make worker` en otra terminal. El transporte de correo debe estar configurado para que se entreguen mensajes fuera del entorno de pruebas.

## Comandos habituales

| Comando | Uso |
| --- | --- |
| `make help` | Ver los objetivos y ejemplos del Makefile. |
| `make up`, `make down`, `make logs S=database` | Gestionar PostgreSQL y Redis. |
| `make test-unit`, `make test-integration`, `make test-functional` | Ejecutar suites de PHPUnit. |
| `make qa`, `make ci` | Ejecutar controles de calidad locales, con pruebas PHP en `make ci`. |
| `make console CMD="debug:router"` | Consultar las rutas registradas. |
| `make migration-diff`, `make migrate`, `make schema-validate` | Generar, aplicar y comprobar el mapeo de una migración. |

Revisa las migraciones generadas y prueba cada cambio de esquema desde una base limpia y desde el esquema anterior cuando proceda. Usa una base de datos de pruebas aislada para las suites que escriben datos. Consulta [calidad](quality.md) y [contribución](../CONTRIBUTING.md) antes de abrir una PR.

## Herramientas opcionales para agentes

- **CodeGraph.** `opencode.json` declara el servidor MCP local. Con el CLI disponible en `PATH`, crea el índice con `codegraph init -y` y usa `codegraph sync` para sincronizarlo manualmente. Desactiva la telemetría con `codegraph telemetry off`.
- **Ponytail.** OpenCode puede cargar las guías versionadas en [`.opencode/skills/`](../.opencode/skills/) bajo demanda. Sigue también las [reglas del repositorio](../AGENTS.md).
- **rtk.** La configuración es global de OpenCode. La integración usa OpenCode ≥ 1.18.29 y requiere que el binario esté disponible para el complemento. [Decisión de adopción](https://github.com/miguel-np/fartura/pull/270)
