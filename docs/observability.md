# Observabilidad y alertas

## Arquitectura

La producción expone /health/live, /health/ready y /metrics. Los logs de aplicación siguen siendo JSON a stderr y deben ser recogidos por Docker/systemd o por el agente de logs del VPS.

La integración de alertas es agnóstica al proveedor. ops/monitor-production.sh ejecuta comprobaciones desde fuera de PHP y entrega las alertas mediante un webhook HTTPS.

## Variables de producción

Añadir a /opt/fartura/.env:

- FARTURA_ROOT=/opt/fartura
- FARTURA_BACKUP_DIR=/opt/fartura/backups/daily
- FARTURA_MONITOR_STATE_DIR=/opt/fartura/monitor-state
- FARTURA_PROJECT_NAME=fartura
- FARTURA_DOMAIN=<dominio público>
- FARTURA_METRICS_TOKEN=<token aleatorio de monitorización, fuera de Git>
- FARTURA_METRICS_TOKEN=<token aleatorio de monitorización, fuera de Git>
- FARTURA_ALERT_WEBHOOK_URL=<endpoint HTTPS>
- FARTURA_ALERT_RECIPIENT=<equipo/canal/guardia>
- FARTURA_ALERT_QUEUE_WARN=100
- FARTURA_ALERT_DISK_WARN=85
- FARTURA_ALERT_BACKUP_MAX_AGE=93600

El webhook y el receptor son configuración/credenciales de producción y no deben entrar en Git.

## Checks

Cada minuto se comprueba HTTPS/TLS, /metrics, liveness, readiness, PostgreSQL, Redis, cola async, cola failed, respuestas HTTP 5xx desde la última comprobación, worker, disco y antigüedad del backup.

Los errores también quedan en stderr de systemd: journalctl -u fartura-monitor.service.

## Métricas y logs externos

Configurar un scraper Prometheus/Grafana/servicio equivalente para https://<FARTURA_DOMAIN>/metrics enviando el header `Authorization: Bearer <FARTURA_METRICS_TOKEN>` enviando el header `Authorization: Bearer <FARTURA_METRICS_TOKEN>` y un agente de logs del VPS para recoger stderr de Docker. Retención inicial recomendada: logs 14 días y métricas 30 días.

Para CPU, memoria y disco, el monitor local genera alertas; las métricas de infraestructura deben recogerse mediante el agente del VPS elegido por el operador. No publicar un node exporter sin controles de red.

## Instalación

sudo install -o root -g root -m 0644 ops/systemd/fartura-monitor.service /etc/systemd/system/fartura-monitor.service
sudo install -o root -g root -m 0644 ops/systemd/fartura-monitor.timer /etc/systemd/system/fartura-monitor.timer
sudo mkdir -p /opt/fartura/monitor-state
sudo chown fartura:fartura /opt/fartura/monitor-state
sudo systemctl daemon-reload
sudo systemctl enable --now fartura-monitor.timer
sudo systemctl start fartura-monitor.service

## Respuesta

Alertas críticas: HTTPS/health, 5xx, worker detenido, backup ausente/fallido y disco alto. Alertas de capacidad: cola async alta y cola failed no vacía. El responsable inicial es el equipo/guardia configurado en FARTURA_ALERT_RECIPIENT.

En staging validar fallos de readiness, worker, 5xx, backup antiguo y disco. Confirmar recepción y scraping autenticado de /metrics. Ejecutar restore drill.
