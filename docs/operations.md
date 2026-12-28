# Operaciones

El repositorio incluye un despliegue para un VPS con Docker Compose. Las comprobaciones que requieren infraestructura se registran en el [roadmap](roadmap.md#validación-en-infraestructura).

## Entorno compartido

- Redis debe estar disponible antes de arrancar el tráfico HTTP que requiera sesión o caché.
- Symfony persiste las sesiones HTTP en Redis mediante `RedisSessionHandler`. Valida el bloqueo de la sesión bajo peticiones concurrentes como parte de la [puesta en producción](https://github.com/miguel-np/fartura/issues/87).
- Messenger usa las colas `async` y `failed` sobre PostgreSQL; el worker se ejecuta como proceso separado.
- El worker se puede ejecutar con `composer worker` y debe gestionarse con una política de reinicio en producción.

## Estado del servicio

- `GET /health/live`: comprueba que el proceso HTTP responde.
- `GET /health/ready`: valida la disponibilidad de PostgreSQL y Redis y devuelve `503` si falla alguna dependencia.
- `GET /health`: alias de compatibilidad para `/health/ready`.

El reverse proxy debe publicar solo los endpoints HTTP de la aplicación y no exponer directamente PostgreSQL ni Redis.

## Base de datos

Las migraciones son parte del release y deben ejecutarse antes de marcar la release como ready.

Las invariantes críticas de Recipe están reforzadas en PostgreSQL:
- una receta debe referenciar a un usuario existente;
- una receta solo puede tener una versión publicada;
- las pruebas de estas restricciones se ejecutan sobre PostgreSQL real en CI.

La migración de autoría aborta de forma explícita si encuentra recetas heredadas sin usuario resoluble; no realiza conversiones silenciosas.

## Despliegue del VPS

### Prerrequisitos

- Docker Engine y Docker Compose Plugin instalados en el VPS.
- DNS de `FARTURA_DOMAIN` apuntando al VPS.
- Firewall permitiendo solo los puertos 80/443 de la aplicación.
- Clon del repositorio en `/opt/fartura/repository`.
- Variables de producción en `/opt/fartura/.env`, fuera de Git.

El fichero de producción debe incluir `APP_ENV=prod`, `APP_DEBUG=0`, `APP_SECRET`, credenciales de PostgreSQL/Redis, `DATABASE_URL`, `REDIS_URL`, `MESSENGER_TRANSPORT_DSN` y `FARTURA_DOMAIN`.

El fichero `$ROOT/.env` debe ser legible solo por el usuario de despliegue: `chmod 600 /opt/fartura/.env`.

### Gestión y rotación de credenciales

- Los secretos viven únicamente en `/opt/fartura/.env`, fuera de Git.
- El entrypoint de los contenedores rechaza una clave vacía y los marcadores de ejemplo conocidos si `APP_ENV=prod`. Genera una clave aleatoria al configurar el entorno.
- La imagen se construye con `APP_SECRET=build-only-secret` para `cache:clear`; el runtime lo sobrescribe siempre desde el `env_file`. No ejecutar nunca la imagen sin el entorno enlazado.
- Los dumps de pre-release se crean con permisos `0600` (umask `077` en `deploy.sh`).
- Rotación de credenciales:
  1. Actualizar los valores en `/opt/fartura/.env`;
  2. aplicar el cambio en el servicio correspondiente (p. ej. `ALTER USER` en PostgreSQL o `CONFIG SET requirepass` en Redis);
  3. relanzar los servicios afectados con `docker compose ... up -d database redis app worker web`.
- Antes de rotar `APP_SECRET`, coordina el drenaje y la recuperación del [correo cifrado en Messenger](messenger-idempotency.md#correo-transaccional-asíncrono). Planifica también el efecto sobre los secretos TOTP que se cifran con esa clave.

### Release

Cada release se identifica por un commit SHA de `main`.

```bash
cd /opt/fartura/repository
sha='SHA_COMPLETO_DEL_COMMIT_APROBADO'
sh ops/deploy.sh "$sha"
```

Sustituye el valor de `sha` por el SHA completo y verifica que pertenece a `main` y superó CI antes de la ejecución manual. El script:

1. Crea un Git worktree bajo `/opt/fartura/releases/<sha>`.
2. Enlaza el entorno externo, guarda la release anterior y actualiza `current`.
3. Construye la imagen de producción.
4. Arranca PostgreSQL y Redis.
5. Genera un dump de emergencia previo a las migraciones.
6. Ejecuta las migraciones de Doctrine.
7. Arranca PHP-FPM, el worker y Caddy.
8. Comprueba `/health/ready` y la portada pública.
9. Conserva siete dumps de pre-release y tres releases.

Estos dumps son snapshots de emergencia y no sustituyen la [copia diaria y el ensayo de restauración](recovery.md).

### Rollback

```bash
cd /opt/fartura/repository
./ops/rollback.sh
```

El rollback cambia la release de aplicación, pero no revierte el esquema PostgreSQL. Solo es seguro cuando la release anterior sigue siendo compatible con el esquema actual. La recuperación de base de datos debe usar un backup/restore probado, no una reversión automática de migraciones.

### Topología

```text
Internet
   |
   v
Internet -> Caddy :80/:443 -> PHP-FPM (app)

Red interna de Docker
- Caddy conecta con app.
- app y worker conectan con PostgreSQL y Redis.
```

Caddy termina HTTPS y reenvía los headers necesarios. Symfony confía únicamente en rangos privados de proxy.

### Media

El [procedimiento de validación de imágenes](media-production-validation.md) comprueba por separado la privacidad del bucket, el acceso a objetos y el procesamiento por el worker.

El primer despliegue sigue siendo de un solo VPS, pero las imágenes de receta no se almacenan en el disco del VPS.

Producción usa **Cloudflare R2** como object storage mediante su API S3-compatible. La configuración de aplicación usa:

- `AWS_REGION=auto`;
- `AWS_ENDPOINT_URL=https://<ACCOUNT_ID>.r2.cloudflarestorage.com`;
- `AWS_S3_BUCKET=<bucket privado de Fartura>`;
- `AWS_ACCESS_KEY_ID` y `AWS_SECRET_ACCESS_KEY` de un token R2 con permisos mínimos sobre ese bucket.

Las credenciales viven únicamente en `/opt/fartura/.env` y no se versionan. El bucket debe permanecer privado y no debe habilitar acceso público. R2 cifra todos los objetos en reposo automáticamente con AES-256; por ello la aplicación no envía el header de SSE de AWS, que la API S3 de R2 no implementa. R2 sí admite checksums SHA-256, que el adapter de Fartura solicita en cada `PutObject`.

El pipeline sigue siendo asíncrono:

1. `POST /api/editor/media` valida tamaño, MIME y dimensiones.
2. Se crea un `media_asset` en estado `pending` y se guarda el original privado.
3. Messenger encola la generación de variantes `thumb`, `medium` y `large` en WebP.
4. El worker actualiza el estado a `processing`, `ready` o `failed`.

Para esta primera versión, Fartura mantiene las credenciales de R2 exclusivamente servidor-servidor. Si posteriormente se necesita entrega directa al navegador, se podrá añadir acceso temporal mediante URLs firmadas sin cambiar el backend de almacenamiento.

## CI/CD

La [guía de CI/CD](ci-cd.md) reúne los controles del artefacto, los secretos SSH y el procedimiento para ejecutar el despliegue desde GitHub Actions.

## Observabilidad

Los logs de producción se emiten en JSON estructurado a stderr para que Docker/systemd puedan recogerlos sin depender del directorio efímero de una release.

- `GET /health/live`: liveness.
- `GET /health/ready`: readiness de PostgreSQL y Redis.
- `GET /metrics`: métricas Prometheus con disponibilidad de dependencias y profundidad de las colas `async`/`failed`.

La métrica de aplicación no debe considerarse un sistema de trazas. Los incidentes deben conservar los logs del runtime y el contexto de la release desplegada.

## Backups y recuperación

Sigue la [guía de recuperación](recovery.md) para programar las copias diarias, configurar la copia remota y ensayar la restauración. Con la copia remota habilitada, la purga local se ejecuta después de comprobar el tamaño y el SHA-256 del objeto descargado.

## Correo transaccional

Los flujos de verificación de correo y recuperación de contraseña usan el mismo puerto de aplicación `App\User\Application\Notification\Mailer`. La aplicación encola el correo cifrado en `async`. El worker lo entrega mediante el transporte configurado en el entorno:

```dotenv
MAILER_MODE=resend
MAILER_FROM=no-reply@example.com
MAILER_API_URL=https://api.resend.com/emails
MAILER_API_KEY=<clave-del-proveedor>
```

El modo `resend` envía mediante HTTPS y considera correcto únicamente un código HTTP 2xx del proveedor. La clave no debe aparecer en Git, imágenes, logs ni documentación pública; debe vivir únicamente en `/opt/fartura/.env` con permisos `0600`.

Para usar `php_mail`, PHP necesita un transporte de correo disponible en el entorno donde se ejecuta el worker. Configurar un MTA en el host no lo pone a disposición del contenedor.

```dotenv
MAILER_MODE=php_mail
MAILER_FROM=no-reply@example.com
```

En este modo, la aceptación por el MTA confirma la entrega al transporte local. Verifica la recepción por separado.

### Configuración del dominio remitente

Antes de activar el transporte de producción:

1. Registrar el dominio remitente en el proveedor elegido.
2. Publicar exactamente los registros SPF y DKIM proporcionados por el proveedor.
3. Publicar un registro DMARC para el dominio remitente. Empezar con una política de monitorización (`p=none`) si el dominio aún no tiene un historial de entregabilidad controlado y endurecerla después.
4. Esperar a que el proveedor marque el dominio como verificado antes de desplegar `MAILER_MODE=resend`.
5. Mantener la identidad usada en `MAILER_FROM` dentro del dominio verificado.

No se deben inventar valores de SPF/DKIM: copiar los registros exactos que entregue el proveedor.

### Validación operativa

Después del despliegue, validar con una cuenta real y una dirección de recuperación independiente:

- registro nuevo → recepción y uso del enlace de verificación;
- recuperación de contraseña → recepción, cambio y rechazo del enlace tras su primer uso;
- enlaces bajo HTTPS y con el dominio esperado;
- comprobación en el panel del proveedor del identificador de mensaje y estado de entrega;
- logs de aplicación ante respuestas no 2xx o errores de conexión.

El worker registra `Transactional email delivery failed.` con el transporte, la clase de excepción y un HMAC del destinatario. Para inspeccionar fallos y reintentar un envío, consulta [Messenger](messenger-idempotency.md#correo-transaccional-asíncrono).
