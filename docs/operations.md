# Operaciones

## Estado actual

La aplicación dispone de runtime compartido con Redis, Messenger sobre PostgreSQL y un procedimiento de despliegue por release para el VPS. La documentación distingue entre infraestructura preparada en código y validaciones que requieren un entorno productivo real.

## Runtime compartido

- Redis debe estar disponible antes de arrancar el tráfico HTTP que requiera sesión o caché.
- Las sesiones usan el handler nativo de phpredis con bloqueo activado; la concurrencia de sesiones en el VPS se valida dentro de la puesta en producción ([#87](https://github.com/miguel-np/fartura/issues/87)).
- Messenger usa las colas `async` y `failed` sobre PostgreSQL; el worker se ejecuta como proceso separado.
- El worker se puede ejecutar con `composer worker` y debe gestionarse con una política de reinicio en producción.

## Health

- `GET /health/live`: liveness; no consulta dependencias.
- `GET /health/ready`: readiness; valida PostgreSQL y Redis y devuelve `503` si no están disponibles.
- `GET /health`: alias de compatibilidad para readiness.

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

- Docker Engine en Linux AMD64 o ARM64, Python 3, curl, Git, flock y sha256sum. El host debe acceder a las fuentes fijadas, registros de imágenes y bases de vulnerabilidades. Compose y Trivy se preparan en el directorio privado del proyecto (`FARTURA_TOOLCHAIN_HOME`, por defecto `$ROOT/toolchains`), no se requiere un plugin global.
- DNS de `FARTURA_DOMAIN` apuntando al VPS.
- Firewall permitiendo solo los puertos 80/443 de la aplicación.
- Clon del repositorio en `/opt/fartura/repository`.
- Variables de producción en `/opt/fartura/.env`, fuera de Git.

El fichero de producción debe incluir `APP_ENV=prod`, `APP_DEBUG=0`, `APP_SECRET`, credenciales de PostgreSQL/Redis, `DATABASE_URL`, `REDIS_URL`, `MESSENGER_TRANSPORT_DSN` y `FARTURA_DOMAIN`.

El fichero `$ROOT/.env` debe ser legible solo por el usuario de despliegue: `chmod 600 /opt/fartura/.env`.

### Gestión y rotación de credenciales

- Los secretos viven únicamente en `/opt/fartura/.env`, fuera de Git.
- El entrypoint de los contenedores aborta el arranque si `APP_ENV=prod` con un `APP_SECRET` vacío o uno de los valores de ejemplo conocidos. Genera un valor aleatorio y conserva su seguridad; el control no certifica la entropía de cualquier valor.
- La imagen se construye con `APP_SECRET=build-only-secret` para `cache:clear`; el runtime lo sobrescribe siempre desde el `env_file`. No ejecutar nunca la imagen sin el entorno enlazado.
- Los dumps de pre-release se crean con permisos `0600` (umask `077` en `deploy.sh`).
- Rotación de credenciales:
  1. Actualizar los valores en `/opt/fartura/.env`;
  2. aplicar el cambio en el servicio correspondiente (p. ej. `ALTER USER` en PostgreSQL o `CONFIG SET requirepass` en Redis);
  3. relanzar los servicios afectados mediante el procedimiento de release iniciado con el SHA actual, que verifica las imágenes antes de arrancarlas.
- Antes de rotar `APP_SECRET`, coordina el drenaje y la recuperación del [correo cifrado en Messenger](messenger-idempotency.md#correo-transaccional-asíncrono). Planifica el efecto sobre los secretos TOTP y las sesiones, y la ventana de mantenimiento. No elimines una clave necesaria para recuperar datos cifrados.

### Release

Cada release se identifica por un commit SHA de `main`.

```bash
cd /opt/fartura/repository
sha=SHA_COMPLETO_DEL_COMMIT_APROBADO
sh ops/deploy.sh "$sha"
```

Sustituye el marcador por el SHA completo y confirma que el CI del commit está aprobado. El workflow de GitHub verifica este requisito automáticamente; la ejecución manual requiere la misma comprobación previa.

El script:

1. comprueba que el SHA pertenece a `main` y que incorpora las políticas de imágenes y herramientas verificadas;
2. crea o reutiliza un worktree sin modificaciones de archivos versionados y enlaza el entorno externo;
3. prepara y verifica el paquete privado de herramientas; construye la imagen de aplicación por SHA y las imágenes de Caddy 2.11.9, PostgreSQL 17.12 y Redis 7.4.12; descarga AWS CLI 2.44.9 por digest;
4. audita las cinco imágenes con una base de vulnerabilidades reciente, bloqueando todas las severidades y comprobando la identidad de cada imagen;
5. si existe una release previa, genera un dump del PostgreSQL ya en ejecución y comprueba su lectura con la imagen nueva antes de cambiar los servicios (no inicia una imagen anterior para obtener el dump);
6. arranca PostgreSQL y Redis con las imágenes ya verificadas, conserva los volúmenes y ejecuta Doctrine migrations;
7. arranca PHP-FPM, worker y Caddy sin descargar ni reconstruir imágenes y comprueba sus identidades;
8. comprueba `/health/ready` y la portada pública;
9. conserva siete dumps de pre-release y al menos las releases actual y anterior, sin forzar la eliminación de worktrees modificados.

Los arranques y la recuperación se serializan mediante el bloqueo de release. Si existe un volumen PostgreSQL sin una release actual, el despliegue se detiene para evitar una inicialización sin copia previa.

Estos dumps son snapshots de emergencia y no sustituyen el backup diario ni el restore drill descritos en docs/recovery.md.

### Rollback

```bash
cd /opt/fartura/repository
./ops/rollback.sh
```

El rollback cambia la release de aplicación, pero no revierte el esquema PostgreSQL. Solo es seguro cuando la release anterior sigue siendo compatible con el esquema actual y sus imágenes locales pasan de nuevo el control de vulnerabilidades. No se reconstruyen ni descargan imágenes en un rollback. Si una release anterior utiliza referencias previas a la política endurecida, se rechaza el rollback: la primera actualización endurecida exige disponer de una copia verificada y de un plan de recuperación. Si el arranque falla después del cambio de release, no se inicia automáticamente una versión antigua; se conserva el dump de pre-release y se sigue el procedimiento de recuperación. La recuperación de base de datos debe usar un backup/restore probado, no una reversión automática de migraciones.

### Topología

```text
Internet
   |
   v
Caddy :80/:443 -> PHP-FPM (app)

Red interna de Docker
  app y worker -> PostgreSQL
  app y worker -> Redis
  worker -> almacenamiento de objetos
```

Caddy termina HTTPS y reenvía los headers necesarios. Symfony confía únicamente en rangos privados de proxy.

### Media

Consulta el [procedimiento de validación de imágenes](media-production-validation.md). El bucket R2 debe permanecer privado; una comprobación de salud correcta no demuestra el acceso al almacenamiento ni el procesamiento por el worker.

El primer despliegue sigue siendo de un solo VPS, pero las imágenes de receta no se almacenan en el disco del VPS.

El entorno de producción está preparado para **Cloudflare R2** como object storage mediante su API S3-compatible. La configuración de aplicación usa:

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

El workflow .github/workflows/ci.yml valida el artefacto productivo antes del release: build de Docker con composer.lock, migración desde el esquema anterior, escaneo de la imagen de aplicación y de las imágenes de servicio antes del arranque completo de PostgreSQL/Redis/PHP-FPM/worker/Caddy y smoke tests de readiness y portada.

El workflow .github/workflows/deploy-production.yml solo acepta un commit de 40 caracteres que sea ancestro de main, con CI completo verificado para ese SHA, y ejecuta ops/deploy.sh contra el VPS mediante el entorno de GitHub production. La documentación detallada de secretos y flujo está en docs/ci-cd.md.

El CI/CD no sustituye backups ni un restore drill; esas prácticas forman parte del runbook de recuperación y deben verificarse operativamente.


## Observabilidad

Los logs de producción se emiten en JSON estructurado a stderr para que Docker/systemd puedan recogerlos sin depender del directorio efímero de una release.

- `GET /health/live`: liveness.
- `GET /health/ready`: readiness de PostgreSQL y Redis.
- `GET /metrics`: métricas Prometheus con disponibilidad de dependencias y profundidad de las colas `async`/`failed`.

La métrica de aplicación no debe considerarse un sistema de trazas. Los incidentes deben conservar los logs del runtime y el contexto de la release desplegada.

## Backups y recuperación

El backup diario se ejecuta mediante `ops/backup.sh` y el timer systemd descrito en `docs/recovery.md`. Los dumps diarios viven fuera del worktree de la release y tienen SHA-256 y validación estructural.

La copia fuera del VPS es opcional hasta configurar `FARTURA_BACKUP_REMOTE_ENABLED=true` y las credenciales dedicadas documentadas en `docs/recovery.md`. Cuando está activada, el trabajo falla si la copia remota o la comprobación de tamaño y SHA-256 de los bytes recuperados no se completan; la purga local ocurre solo después del éxito remoto. No se debe reutilizar el bucket de media para los dumps de PostgreSQL.

Los snapshots pre-<sha>-<timestamp>.dump creados durante un despliegue siguen siendo una protección adicional.

El restore drill utiliza PostgreSQL efímero y prueba una restauración completa del dump. Los objetivos operativos iniciales son RPO 24 h y RTO 60 min; no son SLA.


## Correo transaccional

Los flujos de verificación de correo y recuperación de contraseña usan el mismo puerto de aplicación `App\User\Application\Notification\Mailer`. En producción el transporte se selecciona mediante variables externas:

```dotenv
MAILER_MODE=resend
MAILER_FROM=no-reply@example.com
MAILER_API_URL=https://api.resend.com/emails
MAILER_API_KEY=<clave-del-proveedor>
```

El modo `resend` envía mediante HTTPS y considera correcto únicamente un código HTTP 2xx del proveedor. La clave no debe aparecer en Git, imágenes, logs ni documentación pública; debe vivir únicamente en `/opt/fartura/.env` con permisos `0600`.

Cuando el entorno del worker dispone de un transporte de correo local se puede usar:

```dotenv
MAILER_MODE=php_mail
MAILER_FROM=no-reply@example.com
```

Configurar un MTA en el host no lo pone a disposición del contenedor. En este modo, un envío correcto significa que el MTA disponible para el worker aceptó el mensaje; no demuestra por sí mismo que el correo haya llegado al destinatario.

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

Los errores de entrega se registran como `Transactional email delivery failed.` con el transporte, clase de excepción y HMAC del destinatario; nunca se registra la dirección completa, el token ni la clave del proveedor.
