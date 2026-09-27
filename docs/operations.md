# Operaciones

## Estado actual

La aplicación se prepara para despliegue en VPS. Las decisiones de runtime compartido, workers y despliegue se cierran en las P0 de producción.

## Shared runtime

- Redis debe estar disponible antes de arrancar el tráfico HTTP que requiera sesión o caché.
- Las sesiones usan el handler nativo de phpredis con locking activado.
- Messenger usa las colas `async` y `failed` sobre PostgreSQL; el worker se ejecuta como proceso separado.
- El worker se puede ejecutar con `composer worker` y debe gestionarse con un supervisor/restart policy en producción.

## Health

El endpoint `GET /health` valida conectividad contra PostgreSQL y devuelve `503` cuando la aplicación no puede consultar la base de datos.

El despliegue productivo separará liveness y readiness antes de recibir tráfico.

## Base de datos

Las migraciones son parte del release y deben ejecutarse antes de marcar la release como ready.

Las invariantes críticas de Recipe están reforzadas en PostgreSQL:
- una receta debe referenciar a un usuario existente;
- una receta solo puede tener una versión publicada;
- las pruebas de estas restricciones se ejecutan sobre PostgreSQL real en CI.

La migración de autoría aborta de forma explícita si encuentra recetas heredadas sin usuario resoluble; no realiza conversiones silenciosas.

## Backups

La base de datos de producción debe disponer de backups automáticos gestionados por el entorno de producción, con retención definida.

El backup lógico de emergencia se realiza con:

```bash
pg_dump --format=custom --no-owner --no-acl "$DATABASE_URL" > backup.dump
```

La recuperación se prueba periódicamente en una instancia aislada antes de considerar un backup recuperable:

```bash
pg_restore --clean --if-exists --no-owner --dbname="$RESTORE_DATABASE_URL" backup.dump
```

No se almacenan credenciales en el repositorio. Los secretos de backup pertenecen al entorno de ejecución.

## Observabilidad

- Logs estructurados mediante Monolog.
- Endpoint de health separado de las rutas autenticadas.
- Errores HTTP no deben exponerse con stack traces en producción.
- Las métricas de latencia, errores 5xx, base de datos y workers deben instrumentarse en el proveedor de observabilidad elegido.

## Recuperación

1. Confirmar salud de PostgreSQL, Redis y workers.
2. Congelar cambios de esquema durante la recuperación.
3. Restaurar en una instancia aislada.
4. Ejecutar migraciones compatibles.
5. Validar integridad y endpoints críticos.
6. Cambiar tráfico solo después de la validación.

Los ejercicios de restore deben quedar registrados como evidencia operativa.
