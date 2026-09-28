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
- Logout protegido con CSRF y limpieza de cookies/storage.
- Mutaciones de comunidad protegidas con CSRF explícito y rate limiting.
- Registro protegido con rate limiting por IP.
- Acciones de comunidad y moderación sensibles se emiten al canal de auditoría estructurado.
- 2FA TOTP obligatorio para cuentas administrativas, con secreto cifrado en reposo, códigos de recuperación de un solo uso y bloqueo del perímetro `/admin` hasta verificar el segundo factor.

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

## Gestión de secretos

- Los secretos (APP_SECRET, contraseñas de PostgreSQL/Redis) se inyectan por entorno: `/opt/fartura/.env` en producción, `.env.local` en desarrollo; ambos fuera de Git y con permisos `0600`.
- `.env.example` solo contiene placeholders.
- El historial de Git se escanea en CI con Gitleaks; no subir valores reales ni binarios de credenciales.
- Rotar `APP_SECRET` y contraseñas de base de datos/Redis periódicamente según `docs/operations.md`.
- La imagen de producción no contiene credenciales reales; `APP_SECRET=build-only-secret` es un placeholder de build sobrescrito en runtime.

## Dependencias

Auditar cambios en CI. Las vulnerabilidades conocidas no deben ignorarse sin una mitigación documentada.

## Próximos controles

- #55: recuperación de contraseña y verificación de email.
- #56: revocación y control de sesiones.
- Añadir pruebas dinámicas de seguridad en staging.
