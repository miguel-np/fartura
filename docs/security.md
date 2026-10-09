# Seguridad

Fartura aplica defensa en profundidad, mínimo privilegio, validación server-side y trazabilidad de acciones administrativas.

## Autenticación implementada

- Usuarios persistidos en PostgreSQL.
- Email normalizado a minúsculas y único.
- Password hashing mediante Symfony PasswordHasher.
- Sesiones HTTP almacenadas en Redis con TTL y cookies HttpOnly/SameSite.
- Cada sesión autenticada queda vinculada a una versión por usuario; cambiar la contraseña, desactivar la cuenta o cambiar 2FA incrementa esa versión y revoca las sesiones existentes.
- Login con CSRF.
- Login throttling: máximo 5 intentos por ventana de 15 minutos.
- Checker de cuentas: usuarios desactivados no pueden autenticarse.
- Verificación de email obligatoria antes del login.
- Registro con enlace de verificación de un solo uso, persistido mediante hash y con expiración de 24 horas.
- Recuperación de contraseña mediante enlace de un solo uso, persistido mediante hash y con expiración de 1 hora.
- Al emitir un nuevo token de verificación o recuperación, los anteriores se revocan.
- Los enlaces usados, revocados o caducados dejan de ser válidos; su consumo se hace dentro de una transacción con bloqueo pesimista.
- Solicitudes de recuperación y verificación responden de forma genérica para no revelar si un correo existe.
- Recuperación y reenvío protegidos por rate limiting y CSRF en formularios.
- Entrega de correo desacoplada detrás de `App\User\Application\Notification\Mailer`; producción puede usar un proveedor HTTPS (`MAILER_MODE=resend`) o un MTA local (`MAILER_MODE=php_mail`). Las credenciales del proveedor viven únicamente fuera del repositorio y los fallos de entrega se registran con clase de excepción y un HMAC del destinatario, sin dirección completa, tokens, claves ni mensaje bruto de la excepción. Registro, recuperación y reenvío de verificación mantienen una respuesta pública genérica si falla el transporte; mientras el envío siga siendo síncrono, el reintento queda disponible mediante el flujo de verificación/recuperación y no implica entrega garantizada.
- Logout gestionado por firewall.
- Logout protegido con CSRF y limpieza de cookies/storage.
- Mutaciones de comunidad protegidas con CSRF explícito y rate limiting.
- Registro protegido con rate limiting por IP.
- Acciones de comunidad y moderación sensibles se emiten al canal de auditoría estructurado.
- 2FA TOTP obligatorio para cuentas administrativas, con secreto cifrado en reposo, códigos de recuperación de un solo uso y bloqueo del perímetro `/admin` hasta verificar el segundo factor.

## Protección global contra abuso

La política transversal de rate limiting está documentada en [docs/abuse-protection.md](abuse-protection.md). Aplica límites por IP y por cuenta a búsqueda/autocomplete, media y mutaciones sensibles, con respuestas HTTP 429 homogéneas, `Retry-After` y señales de auditoría. Los controles específicos de autenticación se mantienen como una capa independiente.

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

Minimización y logging sin secretos, contraseñas, tokens o cookies. Los tokens de verificación y recuperación nunca se almacenan en claro.

## Gestión de secretos

- Los secretos (APP_SECRET, contraseñas de PostgreSQL/Redis) se inyectan por entorno: `/opt/fartura/.env` en producción, `.env.local` en desarrollo; ambos fuera de Git y con permisos `0600`.
- El remitente de correo se configura mediante `MAILER_FROM`; el transporte de correo no se configura con credenciales dentro del repositorio.
- `.env.example` solo contiene placeholders.
- El historial de Git se escanea en CI con Gitleaks; no subir valores reales ni binarios de credenciales.
- Rotar `APP_SECRET` y contraseñas de base de datos/Redis periódicamente según `docs/operations.md`.
- La imagen de producción no contiene credenciales reales; `APP_SECRET=build-only-secret` es un placeholder de build sobrescrito en runtime.

## Dependencias

Auditar cambios en CI. Las vulnerabilidades conocidas no deben ignorarse sin una mitigación documentada.

## Próximos controles

- Añadir pruebas dinámicas de seguridad en staging.
