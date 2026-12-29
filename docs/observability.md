# Observabilidad y alertas

## Arquitectura

La aplicación expone `/health/live`, `/health/ready` y `/metrics`. Los logs de aplicación siguen siendo JSON a stderr y deben ser recogidos por Docker/systemd o por el agente de logs del entorno. Cada petición HTTP recibe un `X-Request-Id` aleatorio generado en servidor; el procesador de Monolog lo añade a los eventos emitidos durante esa petición. No se acepta como identificador confiable el valor enviado por el cliente.

La integración de alertas es agnóstica al proveedor. ops/monitor-production.sh ejecuta comprobaciones desde fuera de PHP y entrega las alertas mediante un webhook HTTPS.

## Configuración del monitor

Añadir a /opt/fartura/.env:

- FARTURA_ROOT=/opt/fartura
- FARTURA_BACKUP_DIR=/opt/fartura/backups
- FARTURA_MONITOR_STATE_DIR=/opt/fartura/monitor-state
- FARTURA_PROJECT_NAME=fartura
- FARTURA_DOMAIN=<dominio público>
- FARTURA_METRICS_TOKEN=<token aleatorio de monitorización, fuera de Git>

- FARTURA_ALERT_WEBHOOK_URL=<endpoint HTTPS>
- FARTURA_ALERT_RECIPIENT=<equipo/canal/guardia>
- FARTURA_ALERT_QUEUE_WARN=100
- FARTURA_ALERT_DISK_WARN=85
- FARTURA_ALERT_BACKUP_MAX_AGE=93600

Guarda el token y la configuración del webhook fuera de Git. Si se omite el token, `/metrics` responde con HTTP 404. Si `FARTURA_ALERT_WEBHOOK_URL` está vacío, el monitor registra las alertas en stderr.

## Comprobaciones

Con el temporizador de systemd activo, el monitor comprueba HTTPS, métricas, estado HTTP, PostgreSQL, Redis, las colas `async` y `failed`, respuestas 5xx, el worker, el disco y la antigüedad de la última copia local verificada y, si está habilitada, la de la última copia remota verificada. Cuando termina una ejecución de backup, el monitor también comprueba que la última copia local verificada tenga su copia remota correspondiente.

El monitor termina con un código distinto de cero cuando detecta una incidencia y registra el motivo en `journalctl -u fartura-monitor.service`. El webhook debe devolver HTTP 2xx. Si falla la entrega de una alerta de errores HTTP 5xx, el monitor conserva el contador anterior para volver a intentar avisar en la siguiente ejecución mientras el contador siga por encima de esa lectura.

## Métricas y logs externos

Configurar un scraper Prometheus/Grafana/servicio equivalente para https://<FARTURA_DOMAIN>/metrics enviando el header `Authorization: Bearer <FARTURA_METRICS_TOKEN>` y un agente de logs del entorno para recoger stderr de Docker. Retención inicial recomendada: logs 14 días y métricas 30 días.

El monitor local alerta sobre uso de disco. Recoge CPU, memoria y demás métricas de infraestructura con el agente del entorno.

El endpoint exporta las clases HTTP 1xx–5xx cuando Redis está disponible. `fartura_http_metrics_available` indica si esos contadores pudieron consultarse; `fartura_messenger_queue_metrics_available` indica si las profundidades de cola pudieron medirse. Si una dependencia falla, no se publica una profundidad de cola falsa de cero. Los fallos de readiness/métricas se registran con dependencia y clase de excepción, sin mensaje bruto ni argumentos.

## Instalación

Desde la raíz de la release, con las variables configuradas y el usuario de servicio disponible, ejecuta:

```bash
sudo install -o root -g root -m 0644 ops/systemd/fartura-monitor.service /etc/systemd/system/fartura-monitor.service
sudo install -o root -g root -m 0644 ops/systemd/fartura-monitor.timer /etc/systemd/system/fartura-monitor.timer
sudo mkdir -p /opt/fartura/monitor-state
sudo chown fartura:fartura /opt/fartura/monitor-state
sudo systemctl daemon-reload
sudo systemctl enable --now fartura-monitor.timer
sudo systemctl start fartura-monitor.service
```

## Respuesta

Alertas críticas: HTTPS/health, 5xx, worker detenido, backup ausente/fallido y disco alto. Alertas de capacidad: cola async alta y cola failed no vacía. El responsable inicial es el equipo/guardia configurado en FARTURA_ALERT_RECIPIENT.

En staging deben validarse las alertas y su recuperación antes de dar el procedimiento por aceptado; consulta la sección de verificación. La restauración y las comprobaciones reales de infraestructura se mantienen separadas del CI.


## Verificación automatizada en staging

Con el commit aprobado en ejecución en staging, ejecuta el smoke check desde un host con salida HTTPS:

```bash
FARTURA_DOMAIN=staging.example.com \
FARTURA_METRICS_TOKEN='…' \
sh ops/verify-observability.sh
```

También admite `FARTURA_BASE_URL=https://staging.example.com`. La verificación comprueba liveness, readiness, acceso autenticado a `/metrics`, disponibilidad de métricas de colas y HTTP, estado de PostgreSQL/Redis y formato de los contadores. Nunca interpreta una métrica ausente como un cero sano. El token debe proporcionarse por el entorno y no se debe copiar a tickets ni a logs.

Las pruebas locales `sh tests/Ops/observability-metrics.test.sh` y `sh tests/Ops/production-monitor.test.sh` cubren el contrato de métricas, la entrega fallida y la antigüedad independiente de las copias con respuestas simuladas. Se ejecutan sin red ni credenciales.

Después del smoke check, confirma en staging estos casos operativos en un entorno de pruebas controlado: llegada de `X-Request-Id` a los logs; alerta y recuperación al detener/reiniciar un worker; alerta si Redis o una familia de métricas no está disponible; preservación del último contador HTTP 5xx válido ante una lectura malformada; y ausencia de destinatarios, tokens, cuerpos de correo o mensajes arbitrarios de excepción en logs/alertas. No provoques fallos deliberados contra usuarios o servicios de producción.

## Validación local

Con las dependencias de Composer instaladas, PostgreSQL/Redis accesibles, la base de datos de test creada y sus migraciones aplicadas, ejecuta `sh ops/validate-local.sh`. El script lanza validación de Composer, lint de YAML/Twig/container, schema validate, PHP-CS-Fixer, PHPStan, PHPUnit, Deptrac y pruebas shell de observabilidad. No ejecuta las pruebas E2E de navegador, la construcción de la imagen de producción ni la verificación real de staging. Esas comprobaciones siguen siendo necesarias antes de cerrar la aceptación operacional.
