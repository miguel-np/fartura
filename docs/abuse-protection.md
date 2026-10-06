# Protección contra abuso, spam y automatización

Fartura aplica controles server-side por superficie sensible. La capa global complementa los límites específicos de autenticación y comunidad ya existentes; no sustituye el throttling de login, la validación, CSRF, autorización ni la moderación de contenido.

## Política global

Los limitadores usan el pool compartido `cache.abuse_rate_limiter`, configurado sobre `cache.app` y, por tanto, respaldado por el Redis del runtime de Fartura.

| Superficie | Alcance IP | Alcance cuenta autenticada | Política |
|---|---:|---:|---|
| Operaciones globales sensibles | 240/min | 120/min | Sliding window |
| Búsqueda y autocomplete | 60/min | 30/min | Sliding window |
| Subida/procesado de media | 10 de ráfaga, 5/min de reposición | 5 de ráfaga, 3/min de reposición | Token bucket |
| Mutaciones editoriales, comunitarias y administrativas | 60 de ráfaga, 20/min de reposición | 30 de ráfaga, 10/min de reposición | Token bucket |

Los contadores por cuenta se construyen con un identificador derivado y no dependen del frontend. Las peticiones anónimas quedan limitadas por IP.

## Superficies ya protegidas

Los controles específicos existentes se mantienen porque tienen semántica propia:

- login: máximo 5 intentos fallidos por 15 minutos, con la protección IP + identidad del throttling de Symfony;
- registro: 5 intentos por IP cada 15 minutos;
- recuperación de contraseña: 5 solicitudes por combinación correo + IP cada 15 minutos;
- reenvío de verificación de correo: 5 solicitudes por combinación correo + IP cada 15 minutos;
- mutaciones de comunidad API: throttling específico existente además de la política global.

## Respuesta y auditoría

Cuando un límite se alcanza:

- la aplicación responde con HTTP 429;
- se envía `Retry-After` con el mínimo tiempo de espera calculado;
- las APIs usan el contrato `error.code = rate_limited`;
- la respuesta no revela datos internos ni el motivo concreto que pueda facilitar enumeración;
- se registra una señal de auditoría con superficie, scope, ruta, método, hash de IP, hash de cuenta y tiempo de reintento.

No se introduce CAPTCHA por defecto. El desafío adicional debe reservarse para casos en los que estas señales y límites no sean suficientes.

## Operación

Los límites viven en Redis y pueden endurecerse cambiando configuración, sin repartir reglas de rate limiting por cada módulo. La protección de aplicación no se considera una barrera anti-DDoS: la mitigación de volumen masivo debe existir también en el reverse proxy o en la capa perimetral.

Los tests funcionales cubren límites por IP, límites por cuenta independientemente de la rotación de IP y operaciones costosas de media, además de la política global para mutaciones administrativas.
