# Messenger: idempotencia y recuperación

La cola `async` usa PostgreSQL y `failed` como failure transport. La protección adicional de Fartura se aplica en el worker mediante un registro persistente de procesamiento lógico.

## Contrato

Los mensajes que implementen `App\Shared\Messenger\IdempotentMessage` deben devolver una clave de negocio estable:

- no cambia entre reintentos;
- no se genera de nuevo en cada dispatch;
- identifica la operación lógica, no la ejecución concreta.

El middleware solo actúa al recibir el mensaje desde un transport. La entrega original puede encolarse varias veces; la decisión de deduplicar se toma justo antes del handler. El contrato no intenta hacer idempotentes operaciones que no lo sean: obliga a declarar una clave estable antes de ponerlas en `async`.

Cada operación guarda:

- clase del mensaje;
- clave de idempotencia;
- `correlation_id` estable para toda la vida de la operación;
- `attempt_id` para cada intento efectivo;
- contador de intentos;
- estado `processing`, `completed` o `failed`;
- lease de 50 minutos, por debajo del `redeliver_timeout` de una hora de la cola `async` para recuperar trabajos cuyo worker haya muerto;
- clase de excepción o clasificación segura del último fallo; nunca el mensaje bruto, argumentos, credenciales ni tokens.

El campo `last_error` solo contiene una clasificación segura (normalmente la clase de excepción), no el texto libre de la excepción. Los logs siguen el mismo criterio y no registran mensajes arbitrarios. Una entrega duplicada mientras otra ejecución sigue dentro de su lease se confirma sin volver a ejecutar el handler. Una operación `completed` se ignora en futuras entregas. Una operación `failed` puede volver a ejecutarse en el siguiente retry o en un replay manual. Si un worker muere después del efecto externo y antes de marcar `completed`, el lease permite el replay; por eso los handlers deben usar claves estables y efectos externos deterministas o idempotentes.

## Matriz actual

| Mensaje / operación | Clave estable | Estrategia |
| --- | --- | --- |
| `GenerateImageVariantsMessage` | `assetId` | La fila de idempotencia serializa duplicados. Las rutas `recipes/variants/{assetId}/{name}.webp` son deterministas y se sobrescriben de forma segura al reintentar. El agregado `media_asset` termina en `ready` y los duplicados posteriores son no-op. |
| `RuntimeProbeMessage` | No aplica | El probe solo escribe el mismo valor en caché bajo una clave derivada del token; se considera naturalmente idempotente y no necesita persistencia de procesamiento. |
| Email transaccional asíncrono | HMAC-SHA256 del payload canónico normalizado | Los dispatches del mismo destinatario, asunto y cuerpo comparten clave; cambios reales, como un nuevo token de un solo uso en el cuerpo, producen otra clave. La clave no permite recuperar el contenido y se conserva en reintentos. La idempotencia evita reejecutar operaciones ya marcadas como completadas, pero no convierte el proveedor de correo en exactly-once si el efecto externo se completó y falló la persistencia del estado. |
| Mantenimiento / jobs futuros | No existe actualmente | Cada operación deberá definir una clave de negocio y documentar qué parte del efecto externo es idempotente antes de rutarse a `async`. |

## Correo transaccional asíncrono

En producción, el contrato `Mailer` encola `EncryptedTransactionalEmailMessage` por el transporte `async`. El handler descifra el payload solo dentro del worker y entrega el mensaje al adaptador del proveedor. El sobre persistido contiene el nonce, el ciphertext autenticado y una clave de idempotencia HMAC; no contiene en claro el destinatario, el asunto ni el cuerpo (incluidos los enlaces con tokens de un solo uso).

El cifrado usa libsodium `secretbox` con una clave derivada de `APP_SECRET`. **No se debe rotar `APP_SECRET` mientras haya correos cifrados pendientes o en el transporte de fallidos.** Antes de rotarlo, detén los dispatchers, drena la cola y procesa o elimina de forma deliberada los mensajes fallidos; si ya hay mensajes pendientes, conserva la clave anterior hasta su resolución. No copies los mensajes ni los tokens a tickets o logs para depurar.

El worker se mantiene mediante:

```bash
php bin/console messenger:consume async --keepalive --time-limit=3600 --memory-limit=256M
```

Los errores recuperables siguen la estrategia configurada de cinco reintentos con espera creciente. Agotados los reintentos, el mensaje pasa a `failed`. Sigue el procedimiento de recuperación para revisar y reintentar un mensaje concreto.

El replay conserva la clave de idempotencia cifrada del mensaje. La idempotencia limita duplicados de procesamiento, pero no puede garantizar entrega exactly-once con un proveedor externo ante una caída ocurrida después de que el proveedor acepte el correo y antes de persistir `completed`.

## Recuperación

Para revisar jobs fallidos:

```bash
php bin/console messenger:failed:show
```

Después de corregir la causa, sustituye `123` por el ID del mensaje que quieres reintentar.

```bash
php bin/console messenger:failed:retry 123
```

El replay no borra el registro de `messenger_idempotency`. Una operación `failed` vuelve a `processing`, incrementa `attempts` y conserva el mismo `correlation_id`, lo que permite seguir la historia de todos los intentos.

Si se necesita diagnosticar un job concreto:

```sql
SELECT idempotency_key,
       message_class,
       correlation_id,
       attempt_id,
       status,
       attempts,
       locked_until,
       last_error,
       updated_at
FROM messenger_idempotency
ORDER BY updated_at DESC;
```

Para reencolar cargas de imágenes que siguen en `pending` tras un fallo de publicación en la cola, ejecuta:

```bash
php bin/console media:recover-pending --older-than=15 --limit=100
```

El comando reclama cargas según la antigüedad del último intento, admite hasta 500 elementos por ejecución y actualiza la marca temporal al reclamarlos. Conserva el original y el registro de la imagen para que el worker pueda regenerar las variantes con sus rutas existentes.

El índice de `media_asset` por estado, fecha del último intento e identificador permite recuperar los pendientes más antiguos en el orden de reclamación. La migración que sustituye el índice anterior bloquea escrituras sobre esa tabla mientras PostgreSQL construye el nuevo índice. Tenlo en cuenta al programar el despliegue si el volumen de imágenes es alto.

El transporte asíncrono usa avisos de PostgreSQL y comprueba la cola cada diez segundos cuando está vacía. Esta comprobación recupera mensajes pendientes si el worker no recibió el aviso durante una reconexión.
