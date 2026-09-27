# Seguridad

Defensa en profundidad, mínimo privilegio, validación server-side y auditoría.

## Autenticación

Password hashing de Symfony, recuperación mediante tokens de un solo uso, sesiones seguras y 2FA para cuentas administrativas antes de producción.

## Autorización

Roles + Voters en servidor. Nunca confiar en controles de UI.

## Entrada

Toda entrada externa se considera no confiable.

## Uploads

Validar tamaño, MIME real, extensión y contenido. Los originales son privados; los derivados se sirven por storage/CDN.

## Web

HTTPS, HSTS, CSP, X-Content-Type-Options, Referrer-Policy, Permissions-Policy y rate limiting.

## Datos

Minimización y logging sin secretos.

## Dependencias

Auditar cambios en CI.
