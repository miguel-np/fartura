# Validación operativa de imágenes

La prueba funcional de portada usa una subida real en el entorno de test, procesa el mensaje con el manejador de variantes y comprueba la lectura HTTP antes y después de publicar la receta. Usa almacenamiento local de pruebas. Para validar la cola y R2, ejecuta las comprobaciones siguientes con el worker activo y un bucket de prueba privado.

## Alcance

La subida escribe el original en almacenamiento de objetos, guarda `media_asset` y despacha `GenerateImageVariantsMessage`. El worker produce `thumb`, `medium` y `large` WebP y cambia el asset a `ready`; las excepciones llevan el asset a `failed`. El adaptador S3 compatible usa SHA-256 al subir y no establece ACL pública en la petición. La lectura acepta bytes o un flujo PSR-7 legible y devuelve sus bytes completos; una respuesta sin cuerpo válido o un fallo de lectura se trata como error, no como un objeto vacío. Esto es distinto de demostrar que R2 está configurado de forma privada en el entorno de prueba.

La validación del bucket real sigue pendiente ([#92](https://github.com/miguel-np/fartura/issues/92)). La prueba unitaria del adaptador y el test funcional con storage local no acreditan acceso real a Cloudflare R2, permisos del bucket ni que el worker procese mensajes en ese entorno.

## 1. Preflight sin revelar secretos

En el entorno de prueba, confirmar a través del gestor de secretos/entorno que existen y son correctos, sin imprimir valores:

- `AWS_REGION=auto`;
- `AWS_ENDPOINT_URL` apunta al endpoint R2 de la cuenta correcta;
- `AWS_S3_BUCKET` es el bucket privado destinado a Fartura;
- `AWS_ACCESS_KEY_ID` y `AWS_SECRET_ACCESS_KEY` son un token de mínimo privilegio con permiso de lectura, escritura y borrado de objetos en el bucket.
- El bucket no tiene acceso público habilitado ni un dominio público que permita acceder a los objetos privados.

No ejecutar `printenv`, `env`, `docker compose config` sin filtrar ni comandos que vuelquen `.env`. No copiar credenciales, headers de autenticación, cookies ni URLs firmadas a tickets o logs compartidos.

## 2. Smoke test de escritura/lectura/borrado

Desde el directorio de la versión en prueba, ejecutar:

```sh
ROOT="${FARTURA_ROOT:-/opt/fartura}"
FARTURA_ROOT="$ROOT" sh "$ROOT/current/ops/validate-media-storage.sh"
```

El comando crea un objeto de texto aleatorio bajo `recipes/health-checks/`, lo lee y compara los bytes con `hash_equals`, y trata de borrarlo tanto si la prueba funciona como si falla. No imprime el contenido ni mensajes del proveedor que puedan incluir detalles sensibles. Exige permisos de Put/Get/Delete en el prefix usado. Un fallo de borrado emite la key aleatoria para que operaciones pueda limpiarla en la consola del bucket.

Registrar commit SHA, hora UTC, resultado y operador, nunca valores de entorno. Un resultado correcto confirma el round trip del adaptador configurado en ese contenedor; no demuestra privacidad pública ni el pipeline de imagen.

## 3. Validar el pipeline real de imagen

Con una cuenta editor de pruebas autorizada, subir una imagen de prueba no sensible mediante el flujo de edición:

1. La subida debe responder `202` con un ID y estado inicial `pending`.
2. Consultar de forma restringida el estado, sin exportar datos personales:

   ```sql
   SELECT status, COUNT(*)
   FROM media_asset
   GROUP BY status
   ORDER BY status;

   SELECT id, status, created_at, updated_at
   FROM media_asset
   WHERE status = 'failed'
      OR (status IN ('pending', 'processing')
          AND updated_at < CURRENT_TIMESTAMP - INTERVAL '15 minutes')
   ORDER BY updated_at
   LIMIT 50;
   ```

3. Verificar que el worker consume `async` y que el asset termina en `ready`; debe tener las tres variantes `thumb`, `medium` y `large`, con MIME `image/webp`, dimensiones positivas y bytes mayores que cero.
4. Vincular el asset de prueba a una receta no sensible del entorno de validación y pedir `/media/recipes/{recipeId}/cover/thumb.webp`, `medium.webp` y `large.webp`. Comprobar 200, `Content-Type: image/webp`, ETag y `X-Content-Type-Options: nosniff`. La URL es mutable: la caché debe revalidar cada acceso y solo se responde 304 si la receta sigue siendo elegible públicamente. Probar también la ficha no publicada y un ID no válido: el recurso no debe estar disponible. Las cabeceras nuevas no eliminan copias que ya conservan cachés anteriores.
5. Revisar logs de app/worker solo en el contexto autorizado. No adjuntar stack traces completos, variables de entorno ni payloads de mensajes a informes externos.

La ventana de 15 minutos es una alarma operativa inicial para elementos estancados, no una SLA contractual; ajustarla con latencia real y tráfico medido.

## 4. Privacidad, recuperación y limpieza

- En el panel de R2, verificar explícitamente que el acceso público está desactivado y que las credenciales no permiten listar/administrar otros buckets.
- Desde un contexto no autenticado y sin token, confirmar que ningún objeto original/variante privado se puede recuperar mediante un endpoint público directo. No usar una URL firmada para esta verificación.
- Comprobar que los fallos de job aparecen en la cola `failed`; antes de reintentar, identificar la causa, evitar reintentos repetidos sin corrección y comprobar que la operación es idempotente.
- Eliminar la imagen de prueba/relación con la receta según el flujo soportado y retirar cualquier objeto de prueba huérfano. No borrar objetos de usuarios para “limpiar”.
- La copia de PostgreSQL no incluye los objetos de R2. Confirmar una estrategia de recuperación del bucket (versionado o backup compatible) y ejecutar una prueba de restauración en un entorno controlado antes de considerar la recuperación integral validada.

## Evidencia mínima de cierre

Adjuntar: SHA validado; resultado de `media:storage-check`; estados de cola antes/después; IDs de assets de prueba redactados según la política interna; presencia de las tres variantes; respuestas HTTP y MIME; comprobación independiente de acceso privado; estrategia y resultado de restauración. Hasta que se recopile esa evidencia, la validación de media se mantiene **pendiente**.
