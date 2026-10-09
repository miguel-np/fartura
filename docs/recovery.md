# Recuperación operativa

## Objetivos

Los objetivos iniciales del primer VPS son:

- **RPO objetivo:** 24 horas para el backup programado. Los snapshots pre-release de \`ops/deploy.sh\` son una protección adicional, no parte del RPO garantizado.
- **RTO objetivo:** 60 minutos para recuperar PostgreSQL y volver a servir tráfico con una release conocida.

Son objetivos operativos, no un SLA. Deben recalibrarse con el primer restore drill medido.

## Backup

\`ops/backup.sh\` genera un backup PostgreSQL en formato custom, calcula SHA-256 y valida que el archivo pueda ser inspeccionado por \`pg_restore\`.

El chequeo `pg_isready` se ejecuta dentro del contenedor de PostgreSQL, donde existen `POSTGRES_USER` y `POSTGRES_DB`; no depende de que esas variables estén exportadas en el shell del host. El script comprueba la preparación del servicio antes de generar el dump.

La retención local por defecto es de 14 backups diarios.

El backup programado debe residir fuera del ciclo de vida de las releases. La ubicación recomendada es \`/opt/fartura/backups\`, o un volumen/disco independiente.

Para automatizarlo en el VPS:

1. Ajustar \`User\`/\`Group\` y rutas en \`ops/systemd/fartura-backup.service\`.
2. Instalar ambos ficheros en \`/etc/systemd/system/\`.
3. Ejecutar \`systemctl daemon-reload\`.
4. Habilitar el timer con \`systemctl enable --now fartura-backup.timer\`.
5. Verificar \`systemctl list-timers fartura-backup.timer\`.

Los backups de este procedimiento deben copiarse además a almacenamiento fuera del VPS. El repositorio no contiene credenciales ni una integración de destino remoto; esa integración queda separada del backup local.

## Restore drill

\`ops/restore-drill.sh <dump>\` crea un PostgreSQL efímero, restaura el dump completo y verifica que el esquema \`recipe\` exista después de la restauración.

Ejemplo:

\`\`\`bash
./ops/restore-drill.sh /opt/fartura/backups/daily/fartura-<timestamp>.dump
\`\`\`

El restore drill debe ejecutarse al menos mensualmente y después de cambios importantes de esquema.

## Incidente

Ante corrupción o pérdida de PostgreSQL:

1. Detener el tráfico de escritura.
2. Elegir el backup válido más reciente anterior al incidente.
3. Ejecutar el restore drill sobre una copia antes de tocar la instancia de producción.
4. Restaurar el backup en PostgreSQL de producción o en una instancia de reemplazo.
5. Arrancar la release compatible con el esquema restaurado.
6. Ejecutar \`/health/ready\` y una comprobación funcional de la aplicación.
7. Registrar hora de inicio, backup usado, hora de recuperación y resultado para medir el RTO real.
