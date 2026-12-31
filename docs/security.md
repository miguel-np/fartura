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
- Nunca se confía en restricciones de UI.

### Aprovisionamiento del autor único

El despliegue y el registro de usuarios no conceden roles. La elección entre una cuenta editorial separada y una administradora con ambos permisos requiere autorización operativa. La 2FA sigue siendo obligatoria para administradores. Para una cuenta separada se recomienda activarla y custodiar los códigos de recuperación antes de habilitar la escritura. El comando no cambia la 2FA.

1. Desde una consola restringida del entorno autorizado, contrasta el UUID de la cuenta existente con la identidad aprobada por un canal independiente. No selecciones por correo, nombre ni orden de registro. Registra quién autoriza y ejecuta la operación en la bitácora de acceso. Usa solo datos sintéticos en pruebas.
2. Antes de configurar el UUID, comprueba si la cuenta ya tiene el rol con la vista previa de retirada. Si anuncia una retirada, investiga y revoca el permiso previo con autorización antes de seguir. Configurar una cuenta que ya tiene el rol podría habilitar la escritura inmediatamente.

```sh
# UUID ficticio
php bin/console app:user:editorial-role revoke 01940000-0000-7000-8000-000000000001
```

3. Configura `FARTURA_PUBLISHER_USER_ID` en el entorno de la aplicación y aplica la configuración en todas las instancias y en la consola mediante el procedimiento de despliegue autorizado. Una variable temporal exclusiva de la consola no configura la web.
4. Previsualiza la concesión. Comprueba el UUID y la acción antes de repetir el UUID en la confirmación. La concesión exige una cuenta activa, con correo verificado y UUID designado. Cada ejecución vuelve a comprobar la cuenta bajo bloqueo en PostgreSQL.

```sh
php bin/console app:user:editorial-role grant 01940000-0000-7000-8000-000000000001
php bin/console app:user:editorial-role grant 01940000-0000-7000-8000-000000000001 --confirm=01940000-0000-7000-8000-000000000001
```

5. Verifica el resultado. Cada cambio efectivo de `ROLE_EDITOR` invalida las sesiones de la cuenta y emite `security.editorial_role.changed` en el canal `audit` con UUID, acción y origen. Las vistas previas y repeticiones sin cambios conservan las sesiones. Tras iniciar sesión de nuevo, comprueba el acceso del autor a sus propias recetas, la denegación para lectores, otros editores y administradores sin permiso editorial, y la moderación administrativa tras la 2FA.

### Revocación, rotación y recuperación

Para retirar el permiso, previsualiza y confirma con el UUID anterior. Funciona incluso si la cuenta está inactiva, el correo no está verificado o la configuración ya cambió.

```sh
php bin/console app:user:editorial-role revoke 01940000-0000-7000-8000-000000000001
php bin/console app:user:editorial-role revoke 01940000-0000-7000-8000-000000000001 --confirm=01940000-0000-7000-8000-000000000001
```

Deja `FARTURA_PUBLISHER_USER_ID` vacío en todas las instancias para suspender la escritura. Para rotar, confirma la revocación anterior antes de aprovisionar la nueva cuenta. Las recetas conservan su autor y estado. El sucesor no puede editar las del anterior. Ante un error o compromiso, retira primero el permiso incorrecto, mantén la escritura suspendida y verifica de nuevo la identidad y la seguridad de la cuenta. Para volver al autor anterior, repite el aprovisionamiento autorizado con su UUID original. No modifiques las recetas ni restaures sesiones antiguas.

## Web hardening

Las tres mutaciones de la API editorial de medios exigen el token CSRF de sesión correspondiente mediante `X-CSRF-TOKEN`. La obtención de tokens se limita al autor designado mediante `GET /api/editor/media/csrf`, con respuesta privada y `no-store`; no se admiten tokens en URL ni cuerpo. El editor HTML conserva sus propios tokens por receta. Consulta el [contrato HTTP](api-contracts.md#editorial-media).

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
