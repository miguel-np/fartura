# Recuperación operativa

## Objetivos

Los objetivos iniciales de recuperación son:

- **RPO objetivo:** 24 horas para el backup programado.
- **RTO objetivo:** 60 minutos para recuperar PostgreSQL y volver a servir tráfico con una release conocida.

Son objetivos operativos, no un SLA. Deben recalibrarse con el primer restore drill medido.

## Backup

`ops/backup.sh` genera un backup PostgreSQL en formato custom, calcula SHA-256 y valida que el archivo pueda ser inspeccionado por `pg_restore`.

El chequeo `pg_isready` se ejecuta dentro del contenedor de PostgreSQL, donde existen `POSTGRES_USER` y `POSTGRES_DB`; no depende de que esas variables estén exportadas en el shell del host. El script comprueba que el servicio está en ejecución, corresponde a la imagen PostgreSQL aprobada y está preparado antes de generar el dump. No inicia automáticamente un contenedor existente o antiguo. La validación del dump usa esa imagen, tras un escaneo actualizado. Si el escaneo no puede completarse, el dump y su checksum se conservan sin marcarse como verificados; no se inicia un contenedor adicional, no se realiza copia remota ni se ejecuta la retención.

La retención local por defecto es de 14 backups diarios.

El backup programado debe residir fuera del ciclo de vida de las releases. La ubicación recomendada es `/opt/fartura/backups`, o un volumen/disco independiente.

Para programar las copias con systemd:

1. Ajustar `User`/`Group` y rutas en [el servicio](../ops/systemd/fartura-backup.service). Crear el directorio de copias con los permisos necesarios y verificar que el usuario puede acceder al motor Docker y a las herramientas verificadas.
2. Instalar el servicio y [el temporizador](../ops/systemd/fartura-backup.timer) en `/etc/systemd/system/`. El temporizador está configurado a las 03:15 UTC con retraso aleatorio de hasta 15 minutos.
3. Ejecutar `systemctl daemon-reload`.
4. Habilitar el timer con `systemctl enable --now fartura-backup.timer`.
5. Verificar `systemctl list-timers fartura-backup.timer`.

La copia remota es opt-in para no activar un destino no configurado. El servicio `backup-cli` usa la imagen fijada `amazon/aws-cli:2.44.9@sha256:3bf049eeb7a834034d466c5b3ccd7e7bd77a59ccbb6b47d1ddae058296bd01f1`, disponible solo mediante el perfil Compose `backup`. Cuando se activa, el script sube el dump y el sidecar SHA-256 a un bucket privado distinto del bucket de imágenes, descarga temporalmente el objeto y calcula su SHA-256 sobre los bytes recuperados; compara checksum y tamaño con el original antes de purgar backups locales antiguos. Esta verificación de ida y vuelta genera tráfico de salida/entrada adicional aproximadamente del tamaño del dump, por lo que debe tenerse en cuenta en almacenamiento de gran volumen.

### Configuración de copia remota

Configura estas claves en el `.env` de la release, con valores sin comillas y sin incluir secretos en Git:

```dotenv
FARTURA_BACKUP_REMOTE_ENABLED=true
FARTURA_BACKUP_AWS_REGION=auto
FARTURA_BACKUP_S3_ENDPOINT=https://<endpoint-s3>
FARTURA_BACKUP_S3_BUCKET=<bucket-privado-dedicado-a-backups>
FARTURA_BACKUP_S3_PREFIX=postgres/daily
FARTURA_BACKUP_S3_ACCESS_KEY_ID=<credencial-dedicada>
FARTURA_BACKUP_S3_SECRET_ACCESS_KEY=<secreto-dedicado>
```

Mantén `FARTURA_BACKUP_REMOTE_ENABLED=false` (o sin definir) hasta que el destino exista y esté verificado. Al activarlo, todos los valores salvo el booleano y la región son obligatorios; los valores de acceso deben ser una credencial **dedicada** al bucket de backups, no las credenciales usadas por las imágenes. El script rechaza que el bucket de backups sea igual a `AWS_S3_BUCKET`, obliga a usar un endpoint HTTPS y no imprime credenciales. La política del bucket debe limitarse al prefijo de backups y permitir como mínimo escritura/lectura de objetos para la subida y la comprobación HEAD. Configura privacidad y cifrado en reposo en el proveedor, y una regla de ciclo de vida independiente para la retención remota.

Con `FARTURA_BACKUP_REMOTE_ENABLED=true`, un error en credenciales, subida o comprobación hace que el trabajo falle y **no ejecute la purga local**; el dump local recién creado se conserva para investigación. Si la copia remota no está habilitada, el script registra una advertencia y conserva el flujo local existente. La comprobación de integridad de la copia remota no sustituye la restauración aislada. El script registra el nombre de la última copia local verificada en `last-local-verified` y el de la remota en `last-remote-verified` dentro del directorio de backups. Esos registros se generan al completar las verificaciones de cada copia. El monitor alerta si el registro falta o la copia supera la antigüedad configurada.

## Restore drill

`ops/restore-drill.sh <dump>` crea un PostgreSQL 17.12 efímero sin red a partir de la imagen local aprobada y escaneada, restaura el dump completo y comprueba que las recetas restauradas conservan su autor. En CI se pasa el slug de la receta sintética como segundo argumento para comprobar que también se recuperaron su versión, ingredientes y pasos. El tiempo informado corresponde al simulacro de PostgreSQL e incluye el arranque del contenedor.

Ejemplo:

```bash
sh ops/restore-drill.sh /opt/fartura/backups/daily/fartura-20261009T020000Z.dump
```

Sustituye el nombre de ejemplo por el de una copia de prueba existente. La imagen debe estar disponible localmente (por ejemplo mediante `make up` en desarrollo). No se descargan imágenes alternativas ni se admite una referencia antigua.

El restore drill debe ejecutarse al menos mensualmente y después de cambios importantes de esquema.

Cuando la copia remota esté habilitada, `ops/restore-remote-backup.sh` descarga un dump elegido explícitamente, verifica el sidecar SHA-256, valida que PostgreSQL pueda inspeccionar el archivo y ejecuta el restore drill aislado:

```bash
sh ./ops/restore-remote-backup.sh fartura-20261009T020000Z.dump
```

El nombre debe coincidir exactamente con un backup existente bajo el prefijo configurado. El archivo se descarga a un directorio temporal con permisos restringidos y se elimina al terminar; si quieres conservar evidencia, copia el resultado del drill y su registro operativo fuera de ese directorio. Esta herramienta confirma la integridad por checksum y la restauración del esquema en PostgreSQL efímero, pero no prueba por sí sola una recuperación completa de la aplicación con DNS, secretos, imágenes y tráfico.

## Incidente

Ante corrupción o pérdida de PostgreSQL:

1. Detener el tráfico de escritura.
2. Elegir el backup válido más reciente anterior al incidente.
3. Ejecutar el restore drill sobre una copia antes de tocar la instancia afectada.
4. Restaurar el backup en la instancia PostgreSQL afectada o en una instancia de reemplazo.
5. Arrancar la release compatible con el esquema restaurado.
6. Ejecutar `/health/ready` y una comprobación funcional de la aplicación.
7. Registrar hora de inicio, backup usado, hora de recuperación y resultado para medir el RTO real.
