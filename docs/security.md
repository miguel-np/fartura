# Seguridad

Fartura aplica defensa en profundidad, mínimo privilegio, validación server-side y trazabilidad de acciones administrativas.

## Autenticación implementada

- Usuarios persistidos en PostgreSQL.
- Email normalizado a minúsculas y único.
- Password hashing mediante Symfony PasswordHasher.
- Sesiones HTTP gestionadas por Symfony Security.
- Login con CSRF.
- Login throttling: máximo 5 intentos por ventana de 15 minutos.
- Checker de cuentas: usuarios desactivados no pueden autenticarse.
- Logout gestionado por firewall.
- 2FA para cuentas administrativas queda como requisito antes de producción.

## Autorización

- ROLE_USER, ROLE_EDITOR y ROLE_ADMIN.
- Jerarquía: admin → editor → user.
- /admin exige ROLE_ADMIN.
- Las decisiones de edición de recetas se encapsulan en RecipeVoter.
- Nunca se confía en restricciones de UI.

## Web hardening

Las respuestas incluyen:
- X-Content-Type-Options: nosniff.
- Referrer-Policy.
- Permissions-Policy restrictiva.
- Content-Security-Policy con frame-ancestors 'none', base-uri 'self' y form-action 'self'.
- HSTS cuando la petición usa HTTPS.

## Entrada

Toda entrada externa se considera no confiable: formularios, JSON, query params, cabeceras, uploads e importaciones.

## Uploads

Validar tamaño, MIME real, extensión y contenido. Los originales son privados; los derivados se sirven mediante storage/CDN.

## Datos

Minimización y logging sin secretos, contraseñas, tokens o cookies.

## Dependencias

Auditar cambios en CI. Las vulnerabilidades conocidas no deben ignorarse sin una mitigación documentada.

## Próximos controles

- 2FA administrativa antes de producción.
- Recuperación de contraseña con tokens de un solo uso.
- Gestión de sesiones y revocación.
- Auditoría de acciones administrativas.
- Pruebas dinámicas de seguridad en staging.
