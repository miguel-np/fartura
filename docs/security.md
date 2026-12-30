# Seguridad

Fartura aplica defensa en profundidad, mínimo privilegio, validación server-side y trazabilidad de acciones administrativas.

## Autenticación implementada

- Usuarios persistidos en PostgreSQL.
- Email normalizado a minúsculas y único.
- Password hashing mediante Symfony PasswordHasher.
- Sesiones HTTP almacenadas en Redis con TTL y cookies HttpOnly/SameSite. La revocación individual y la persistencia se coordinan atómicamente en Redis. El identificador revocado deja de ser válido; las escrituras tardías no restauran sesiones eliminadas o caducadas. La marca de revocación dura lo mismo que la sesión y un identificador nuevo sigue el flujo normal de autenticación.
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
- El registro, la recuperación y el reenvío encolan el correo transaccional cifrado mediante el puerto `App\User\Application\Notification\Mailer`. La respuesta al usuario es genérica y la entrega se procesa en el worker.
- Los fallos de entrega siguen la política de reintentos de Messenger. Los registros incluyen la clase de excepción y un HMAC del destinatario. Consulta [operaciones de correo](operations.md#correo-transaccional) e [idempotencia](messenger-idempotency.md#correo-transaccional-asíncrono).
- Logout gestionado por firewall.
- Logout protegido con CSRF y limpieza de cookies/storage.
- Mutaciones de comunidad protegidas con CSRF explícito y rate limiting.
- Registro protegido con rate limiting por IP.
- Acciones de comunidad y moderación sensibles se emiten al canal de auditoría estructurado.
- 2FA TOTP obligatorio para cuentas administrativas, con secreto cifrado en reposo y códigos de recuperación de un solo uso. Una sesión autenticada que requiere configurar o verificar el segundo factor solo puede completar el reto correspondiente o cerrar sesión; las solicitudes a la API se rechazan con 403. La configuración administrativa y la ordinaria comparten comprobación de contraseña, CSRF y límite de intentos. La configuración, desactivación y consumo de códigos de recuperación comprueban la cuenta y su versión bajo el bloqueo transaccional de PostgreSQL. Cambiar el segundo factor invalida los tokens de seguridad pendientes; la limpieza de otras sesiones se realiza después de confirmar el cambio.

## Protección global contra abuso

La política transversal de rate limiting está documentada en [protección contra abuso](abuse-protection.md). Aplica límites por IP y por cuenta a búsqueda/autocomplete, media y mutaciones sensibles, con respuestas HTTP 429 homogéneas, `Retry-After` y señales de auditoría. Los controles específicos de autenticación se mantienen como una capa independiente.

## Autorización

- ROLE_USER, ROLE_EDITOR y ROLE_ADMIN.
- Editor y admin heredan únicamente ROLE_USER; ROLE_ADMIN no concede por sí mismo el permiso editorial.
- /admin exige ROLE_ADMIN.
- El recetario permite escritura a una única identidad designada: el UUID estable configurado en `FARTURA_PUBLISHER_USER_ID` y el rol explícito `ROLE_EDITOR` deben coincidir. Las rutas editoriales HTML, API y medios exigen el mismo permiso `RECIPE_PUBLISHER`; el autor solo gestiona sus propias recetas. Si falta o no es válido el UUID, nadie puede escribir. Los lectores conservan favoritos, colecciones, opiniones y denuncias; la moderación permanece separada. No se convierte una cuenta administradora por defecto en editora ni se reasignan recetas existentes.
- Antes de un despliegue autorizado, el operador debe verificar el UUID estable de la única cuenta que editará (no correo), asignar expresamente ROLE_EDITOR y configurar la variable en el entorno de la aplicación. Confirmar que la escritura se deniega a los demás usuarios y que el administrador conserva su 2FA obligatoria. No existe una promoción automática de usuarios ni se cambia ninguna cuenta durante el despliegue por defecto. No almacenar credenciales ni datos de usuarios reales en los fixtures o documentación.
- Nunca se confía en restricciones de UI.

## Web hardening

Las respuestas incluyen:
- X-Content-Type-Options: nosniff.
- Referrer-Policy.
- Permissions-Policy restrictiva.
- Content-Security-Policy restrictiva con `default-src 'self'`, `frame-ancestors 'none'`, `base-uri 'self'` y `form-action 'self'`. Las páginas editoriales que necesitan importar módulos usan un nonce aleatorio por respuesta y `Cache-Control: private, no-store`, sin habilitar `unsafe-inline`.
- HSTS cuando la petición usa HTTPS.

## Entrada

Toda entrada externa se considera no confiable: formularios, JSON, query params, cabeceras, uploads e importaciones.

## Uploads

Las subidas validan tamaño, MIME y dimensiones antes de registrar un asset. Los originales y las variantes permanecen privados en el almacenamiento; las portadas públicas se sirven desde la aplicación según la disponibilidad de la receta. No publicar objetos directamente ni asumir que la validación del MIME sustituye un presupuesto de procesamiento de imágenes.

## Datos

Minimización y logging sin secretos, contraseñas, tokens o cookies. Los tokens de verificación y recuperación nunca se almacenan en claro.

Los registros JSON de Symfony/Monolog redactan los tokens temporales presentes en rutas de recuperación o verificación (ES/GL), incluso cuando aparecen en excepciones, objetos serializables o URLs percent-encoded. Conservan método, estado/route y correlación. El formato de acceso PHP-FPM omite URI, query, usuario remoto y cabeceras de entrada; mantiene método, estado, duración, PID y el identificador de respuesta generado por el servidor. Caddy filtra las rutas sensibles y los identificadores hexadecimales opacos del URI/referente en sus errores de runtime; no se habilita el acceso log ni el logging de credenciales. El CI preserva diagnósticos HTTP saneados, no el log bruto del servidor de navegador.

Estas medidas se validan con fixtures sintéticos: pruebas PHP de registros serializados, prueba de imagen FPM tras un token desconocido y prueba de un error temporal del proxy Caddy en la pila CI desechable (restaurando la aplicación antes de las pruebas de carga). No certifican ni modifican registros históricos de una instalación real. Los procedimientos de acceso/retención o rotación en producción requieren revisión operativa autorizada.

## Gestión de secretos

- Los secretos (APP_SECRET, contraseñas de PostgreSQL/Redis) se inyectan por entorno: `/opt/fartura/.env` en producción, `.env.local` en desarrollo; ambos fuera de Git y con permisos `0600`.
- El remitente de correo se configura mediante `MAILER_FROM`; el transporte de correo no se configura con credenciales dentro del repositorio.
- `.env.example` solo contiene placeholders.
- El historial de Git se escanea en CI con Gitleaks; no subir valores reales ni binarios de credenciales.
- Planificar la rotación de credenciales según el [procedimiento operativo](operations.md#gestión-y-rotación-de-credenciales).
- La imagen de producción no contiene credenciales reales; `APP_SECRET=build-only-secret` es un placeholder de build sobrescrito en runtime.

## Dependencias

El [CI](ci-cd.md) verifica las dependencias Composer/npm, los binarios Go enlazados y las imágenes de servicio y de aplicación mediante auditorías complementarias, Trivy y OSV. Los resultados del inventario de fuentes externas se distinguen de los módulos realmente enlazados. No relajar los bloqueos de seguridad para integrar un cambio.

## Validación operativa

Las comprobaciones de seguridad de una instalación real (incluidos HTTPS, configuración de secretos, aislamiento de servicios y acceso al almacenamiento privado) se realizan en un entorno autorizado. El resultado del CI no certifica por sí solo la seguridad de producción. Comunica vulnerabilidades mediante el [procedimiento responsable](../.github/SECURITY.md).

## Identidad estable de comunidad y espacio personal

Las lecturas y escrituras personales reciben el UUID de la cuenta autenticada, no su correo mutable. El puerto de identidad activa comprueba ese UUID contra PostgreSQL; un correo reasignado no puede cambiar el propietario de una operación ya autenticada. Se conservan las comprobaciones de sesión, autorización, CSRF y las restricciones de cierre de cuenta.
