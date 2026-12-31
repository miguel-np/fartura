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

Confirma que el despliegue, el proyecto Compose, los logs y el destino de alertas corresponden a staging. Anota el SHA desplegado y acuerda una ventana de prueba con la guardia. Usa un destino de alertas de prueba y restaura cada servicio antes de provocar el siguiente fallo.

Con `FARTURA_METRICS_TOKEN` ya inyectado en el entorno por el gestor de secretos de staging, ejecuta desde un host autorizado con salida HTTPS:

```bash
FARTURA_BASE_URL=https://staging.example.com sh ops/verify-observability.sh
```

También admite `FARTURA_DOMAIN=staging.example.com`. La verificación exige HTTP 200 para liveness, readiness y `/metrics` autenticado, los cuatro gauges de disponibilidad a 1 y valores numéricos para ambas colas y el contador 5xx. Conserva solo las líneas de estado y métricas que imprime el script. Mantén fuera de la evidencia el cuerpo de `/metrics` y las cabeceras de autenticación.

Las pruebas locales `sh tests/Ops/observability-metrics.test.sh` y `sh tests/Ops/production-monitor.test.sh` cubren el contrato de métricas, la entrega fallida y la antigüedad independiente de las copias con respuestas simuladas. Se ejecutan sin red ni credenciales.

Después del smoke check, ejecuta estos escenarios solo en staging controlado:

1. Detén `worker` y ejecuta el monitor de staging o espera su siguiente ejecución. Confirma la recepción en el canal de prueba de `Messenger worker is not running.` Arranca de nuevo `worker` y confirma que está en ejecución y que el monitor deja de emitir ese aviso.
2. Detén Redis y toma una muestra durante el fallo. Comprueba liveness HTTP 200 y readiness HTTP 503. Verifica en el canal de prueba los avisos de Redis y de contadores HTTP no disponibles, o el aviso de `/metrics` no disponible si el scrape falla. Arranca Redis, repite el smoke check y confirma en el monitor que han cesado los avisos de dependencia. El monitor puede avisar de los 5xx acumulados durante la ventana.
3. En una petición de prueba que genere un evento de aplicación, compara el `X-Request-Id` de la respuesta con el `request_id` del evento JSON en el colector. Una comprobación de readiness durante el fallo de Redis genera `readiness.dependency_check_failed`. Revisa en el origen y en el destino de alertas que el contenido observado esté libre de direcciones, tokens, cuerpos y mensajes brutos de excepciones. Limita la evidencia a campos permitidos como evento, componente, estado, hora e identificador de esa petición de prueba.

En la issue [#235](https://github.com/miguel-np/fartura/issues/235), adjunta el SHA, la ventana UTC, la salida revisada del smoke check, el texto de cada alerta recibida y la hora de recepción y recuperación de cada escenario. Para la correlación y privacidad, adjunta solo los campos revisados y el resultado. Un HTTP 2xx del webhook confirma que el receptor aceptó el envío. Para verificar la recepción, consulta también el canal de destino.

## Validación local

Con las dependencias de Composer instaladas, PostgreSQL/Redis accesibles, la base de datos de test creada y sus migraciones aplicadas, ejecuta `sh ops/validate-local.sh`. El script lanza validación de Composer, lint de YAML/Twig/container, schema validate, PHP-CS-Fixer, PHPStan, PHPUnit, Deptrac y pruebas shell de observabilidad. No ejecuta las pruebas E2E de navegador, la construcción de la imagen de producción ni la verificación real de staging. Esas comprobaciones siguen siendo necesarias antes de cerrar la aceptación operacional.
