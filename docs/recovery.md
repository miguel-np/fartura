# Recuperación operativa

## Objetivos

Los objetivos iniciales del primer VPS son:

- **RPO objetivo:** 24 horas para el backup programado. Los snapshots pre-release de `ops/deploy.sh` son una protección adicional, no parte del RPO garantizado.
- **RTO objetivo:** 60 minutos para recuperar PostgreSQL y volver a servir tráfico con una release conocida.

Son objetivos operativos, no un SLA. Deben recalibrarse con el primer restore drill medido.

## Backup

`ops/backup.sh` genera un backup PostgreSQL en formato custom, calcula SHA-256 y valida que el archivo pueda ser inspeccionado por `pg_restore`.

El chequeo `pg_isready` se ejecuta dentro del contenedor de PostgreSQL, donde existen `POSTGRES_USER` y `POSTGRES_DB`; no depende de que esas variables estén exportadas en el shell del host. El script comprueba la preparación del servicio antes de generar el dump.

El script conserva los 14 archivos de copia diaria más recientes y sus ficheros SHA-256.

El backup programado debe residir fuera del ciclo de vida de las releases. La ubicación recomendada es `/opt/fartura/backups`, o un volumen/disco independiente.

Para automatizarlo en el VPS:

1. Ajustar `User`/`Group` y rutas en `ops/systemd/fartura-backup.service`.
2. Crear el directorio de copias con permisos de escritura para el usuario del servicio y verificar que ese usuario puede ejecutar Docker Compose.
3. Instalar [el servicio](../ops/systemd/fartura-backup.service) y [el temporizador](../ops/systemd/fartura-backup.timer) en `/etc/systemd/system/`. El temporizador se programa a las 03:15 UTC con un retraso aleatorio de hasta 15 minutos.
4. Ejecutar `systemctl daemon-reload`.
5. Habilitar el temporizador con `systemctl enable --now fartura-backup.timer`.
6. Verificar `systemctl list-timers fartura-backup.timer`.

La copia fuera del VPS es opt-in para no activar un destino no configurado. El servicio `backup-cli` usa la imagen fijada `amazon/aws-cli:2.37.5`, disponible solo mediante el perfil Compose `backup`. Cuando se activa, el script sube el dump y el sidecar SHA-256 a un bucket privado distinto del bucket de imágenes, descarga temporalmente el objeto y calcula su SHA-256 sobre los bytes recuperados; compara checksum y tamaño con el original antes de purgar backups locales antiguos. Esta verificación de ida y vuelta genera tráfico de salida/entrada adicional aproximadamente del tamaño del dump, por lo que debe tenerse en cuenta en almacenamiento de gran volumen.

### Configuración de copia remota

Configura estas claves en el fichero externo `/opt/fartura/.env` que enlaza la release. Usa valores sin comillas y conserva el fichero fuera de Git.

```dotenv
FARTURA_BACKUP_REMOTE_ENABLED=true
FARTURA_BACKUP_AWS_REGION=auto
FARTURA_BACKUP_S3_ENDPOINT=https://<endpoint-s3>
FARTURA_BACKUP_S3_BUCKET=<bucket-privado-dedicado-a-backups>
FARTURA_BACKUP_S3_PREFIX=postgres/daily
FARTURA_BACKUP_S3_ACCESS_KEY_ID=<credencial-dedicada>
FARTURA_BACKUP_S3_SECRET_ACCESS_KEY=<secreto-dedicado>
```

Activa la copia remota después de preparar un bucket privado dedicado, un endpoint HTTPS y credenciales con permisos de escritura y lectura de objetos en el prefijo elegido. La región predeterminada es `auto` y el prefijo predeterminado es `postgres/daily`. Configura el cifrado en reposo y la retención remota en el proveedor.

Si falla la subida o la verificación de los objetos descargados, el trabajo termina con error y conserva las copias locales. La comprobación de SHA-256 y tamaño precede a la purga local. Realiza periódicamente el ensayo de restauración para comprobar que la copia remota se puede recuperar.

## Ensayo de restauración

`ops/restore-drill.sh` crea un PostgreSQL efímero, restaura el dump y verifica la existencia de la tabla `public.recipe`.

Sustituye el nombre de ejemplo por el de una copia existente.

```bash
sh ops/restore-drill.sh /opt/fartura/backups/daily/fartura-20261009T020000Z.dump
```

El restore drill debe ejecutarse al menos mensualmente y después de cambios importantes de esquema.

Cuando la copia remota esté habilitada, `ops/restore-remote-backup.sh` descarga un dump elegido explícitamente, verifica el sidecar SHA-256, valida que PostgreSQL pueda inspeccionar el archivo y ejecuta el restore drill aislado:

```bash
sh ops/restore-remote-backup.sh fartura-20261009T020000Z.dump
```

El nombre debe coincidir exactamente con un backup existente bajo el prefijo configurado. El archivo se descarga a un directorio temporal con permisos restringidos y se elimina al terminar; si quieres conservar evidencia, copia el resultado del drill y su registro operativo fuera de ese directorio. Esta herramienta confirma la integridad por checksum y la restauración del esquema en PostgreSQL efímero, pero no prueba por sí sola una restauración completa de producción con DNS, secretos, media y tráfico real.

## Incidente

Ante corrupción o pérdida de PostgreSQL:

1. Detener el tráfico de escritura.
2. Elegir el backup válido más reciente anterior al incidente.
3. Ejecutar el restore drill sobre una copia antes de tocar la instancia de producción.
4. Restaurar el backup en PostgreSQL de producción o en una instancia de reemplazo.
5. Arrancar la release compatible con el esquema restaurado.
6. Consultar `/health/ready` por HTTPS y comprobar un flujo funcional de la aplicación.
7. Registrar hora de inicio, backup usado, hora de recuperación y resultado para medir el RTO real.
