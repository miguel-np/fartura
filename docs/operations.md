# Operaciones

## Health

El endpoint `GET /health` valida conectividad contra PostgreSQL y devuelve `503` cuando la aplicación no puede consultar la base de datos.

## Backups

La base de datos de producción debe disponer de backups automáticos gestionados por el proveedor de PostgreSQL, con retención mínima definida por el entorno.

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
