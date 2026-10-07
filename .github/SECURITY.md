# Seguridad

## Reporte responsable

No publiques vulnerabilidades explotables, credenciales, tokens, datos personales ni payloads destructivos en Issues o PRs.

Utiliza un canal privado de GitHub con un maintainer del repositorio. Si el repositorio habilita GitHub Private Vulnerability Reporting, utilízalo como vía preferente.

No asumas un SLA público de respuesta. La prioridad se determina por impacto, explotabilidad y alcance.

## Información útil

Incluye, siempre que sea seguro compartirla:

- componente o ruta afectada;
- versión o commit afectado;
- precondiciones;
- impacto observado;
- pasos mínimos de reproducción;
- mitigación temporal conocida;
- evidencia no sensible.

Redacta secretos y evita adjuntar bases de datos, credenciales o datos personales.

## Cambios de seguridad

Las PRs de hardening deben incluir:

- amenaza o riesgo que se pretende reducir;
- mitigación aplicada;
- tests de regresión o verificación;
- impacto operativo;
- documentación actualizada cuando cambie el comportamiento de producción.
