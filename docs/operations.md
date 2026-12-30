# Operaciones

## Estado actual

La aplicación usa Redis para el estado compartido y PostgreSQL para las colas de Messenger.

## Runtime compartido

- Redis debe estar disponible antes de arrancar el tráfico HTTP que requiera sesión o caché.
- Las sesiones usan el handler nativo de phpredis con bloqueo activado.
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

## Topología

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

## Media

Consulta el [procedimiento de validación de imágenes](media-production-validation.md). El bucket R2 debe permanecer privado; una comprobación de salud correcta no demuestra el acceso al almacenamiento ni el procesamiento por el worker.

El adaptador de almacenamiento de objetos admite **Cloudflare R2** mediante su API compatible con S3. La configuración de aplicación usa:

- `AWS_REGION=auto`;
- `AWS_ENDPOINT_URL=https://<ACCOUNT_ID>.r2.cloudflarestorage.com`;
- `AWS_S3_BUCKET=<bucket privado de Fartura>`;
- `AWS_ACCESS_KEY_ID` y `AWS_SECRET_ACCESS_KEY` de un token R2 con permisos mínimos sobre ese bucket.

Las credenciales viven únicamente en `/opt/fartura/.env` y no se versionan. El bucket debe permanecer privado y no debe habilitar acceso público. R2 cifra todos los objetos en reposo automáticamente con AES-256; por ello la aplicación no envía el header de SSE de AWS, que la API S3 de R2 no implementa. R2 sí admite checksums SHA-256, que el adapter de Fartura solicita en cada `PutObject`.

El autor designado puede gestionar la portada opcional desde la lista o un borrador guardado. La candidata queda vinculada de forma privada e independiente de las versiones del texto; se puede consultar el estado, previsualizar cuando esté lista y confirmar la asociación. La foto vigente no se cambia durante el procesamiento de una nueva. Cancelar o quitar una portada no elimina objetos de almacenamiento. Las variantes JPEG se orientan según EXIF antes de generar WebP (no se conserva la metadata de la imagen en las variantes). El CI usa imágenes sintéticas y almacenamiento local privado, no el bucket real.

El pipeline sigue siendo asíncrono:

1. La carga editorial valida MIME, máximo 8 MiB, 10.000 px por eje y 16 megapíxeles. PHP-FPM admite 8 MiB por archivo y 10 MiB de cuerpo multipart; el worker revalida el original antes de decodificar.
2. Se crea un `media_asset` en estado `pending` y se guarda el original privado.
3. Messenger encola la generación de variantes `thumb`, `medium` y `large` en WebP, acotadas por ambos ejes a 320/768/1600 px, respetando la relación de aspecto.
4. El worker actualiza el estado a `processing`, `ready` o `failed`.

Para esta primera versión, Fartura mantiene las credenciales de R2 exclusivamente servidor-servidor. Si posteriormente se necesita entrega directa al navegador, se podrá añadir acceso temporal mediante URLs firmadas sin cambiar el backend de almacenamiento.


## Integración continua

El workflow .github/workflows/ci.yml valida la imagen de aplicación en una pila aislada: build de Docker con composer.lock, migración desde el esquema anterior, escaneo de la imagen de aplicación y de las imágenes de servicio antes del arranque completo de PostgreSQL/Redis/PHP-FPM/worker/Caddy y smoke tests de readiness y portada.

El CI no sustituye backups ni un restore drill; esas prácticas forman parte del runbook de recuperación y deben verificarse operativamente.


## Observabilidad

Los logs de producción se emiten en JSON estructurado a stderr para que Docker/systemd puedan recogerlos sin depender del directorio efímero de una release.

- `GET /health/live`: liveness.
- `GET /health/ready`: readiness de PostgreSQL y Redis.
- `GET /metrics`: métricas Prometheus con disponibilidad de dependencias y profundidad de las colas `async`/`failed`.

La métrica de aplicación no debe considerarse un sistema de trazas. Los incidentes deben conservar los logs del runtime y el contexto de la versión en ejecución.

## Backups y recuperación

El backup diario se ejecuta mediante `ops/backup.sh` y el timer systemd descrito en `docs/recovery.md`. Los dumps diarios viven fuera del worktree de la release y tienen SHA-256 y validación estructural.

La copia remota es opcional hasta configurar `FARTURA_BACKUP_REMOTE_ENABLED=true` y las credenciales dedicadas documentadas en `docs/recovery.md`. Cuando está activada, el trabajo falla si la copia remota o la comprobación de tamaño y SHA-256 de los bytes recuperados no se completan; la purga local ocurre solo después del éxito remoto. No se debe reutilizar el bucket de media para los dumps de PostgreSQL.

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
4. Esperar a que el proveedor marque el dominio como verificado antes de activar `MAILER_MODE=resend`.
5. Mantener la identidad usada en `MAILER_FROM` dentro del dominio verificado.

No se deben inventar valores de SPF/DKIM: copiar los registros exactos que entregue el proveedor.

### Validación operativa

En un entorno de prueba, validar con una cuenta de prueba y una dirección de recuperación independiente:

- registro nuevo → recepción y uso del enlace de verificación;
- recuperación de contraseña → recepción, cambio y rechazo del enlace tras su primer uso;
- enlaces bajo HTTPS y con el dominio esperado;
- comprobación en el panel del proveedor del identificador de mensaje y estado de entrega;
- logs de aplicación ante respuestas no 2xx o errores de conexión.

Los errores de entrega se registran como `Transactional email delivery failed.` con el transporte, clase de excepción y HMAC del destinatario; nunca se registra la dirección completa, el token ni la clave del proveedor.
