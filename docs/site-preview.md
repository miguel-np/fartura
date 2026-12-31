# Vista pública de demostración para Sites

La Site de demostración es un consumidor de una exportación estática, no un despliegue de Symfony ni del dominio de producción. El objetivo es que las actualizaciones horarias no dependan de instalar PHP, PostgreSQL o Redis en el entorno de Sites.

## Artefacto de CI

El job de navegador ya arranca el servidor PHP aislado con la base sintética y Redis. Antes de ejecutar la suite, `tests/E2E/export-public-preview.php` prepara temporalmente el nombre público del autor sintético, llama al exportador y restaura el valor previo. No usa cuentas reales, producción, almacenamiento de objetos ni servicios externos. La exportación es parte de la comprobación de navegador en todas las PR; el archivo ZIP `fartura-public-preview` solo se publica como artefacto de la rama `main` cuando el job ha superado sus controles.

El artefacto contiene:

- `manifest.json`: esquema 1, revisión exacta de Git, modo `synthetic-public-ssr`, rutas, nombres de archivo, hashes SHA-256, destinos de navegación, mapa de rutas protegidas a acceso, y cualquier recurso omitido explícitamente.
- `pages/`: 20 documentos HTML obtenidos del servidor Symfony, en ES/GL: inicio, catálogo, búsqueda con y sin resultados, ficha de la receta sintética (contenido ES disponible en interfaz GL), autor, acceso, registro y solicitudes de recuperación/verificación.
- `public/`: solo las hojas de estilo y archivos JavaScript locales que referencian las páginas.

El exportador rechaza rutas no locales, enlaces sin destino previsto, activos inesperados, tokens, correos del fixture, valores privados y contenido activo externo. Elimina formularios POST reales (conserva su composición, pero convierte la acción en una vista inerte), campos ocultos, analítica, SEO indexable/JSON-LD y credenciales. No existe un backend en la demo. Se omite explícitamente una imagen decorativa remota de un selector legado que no aparece en ninguna de las vistas capturadas; si alguna vista futura la requiere, el exportador falla en vez de simular un recurso.

## Consumidor Sites

1. Leer el SHA actual de `main`. Buscar la ejecución CI de evento `push` (o manual programada sobre el mismo SHA) en esa rama, verificar el estado exitoso del workflow y **los nueve controles obligatorios**. Nunca usar un artefacto de una PR o una revisión distinta.
2. Descargar `fartura-public-preview`. Aceptar solo el esquema esperado y la revisión exacta de `manifest.json`. Verificar rutas relativas sin escapes, tamaños y SHA-256 de todos los archivos. Si falta el artefacto o falla un control, conservar la publicación anterior.
3. Incorporar las páginas y activos al exportador estático existente del Site: mapear el destino de cada enlace a su página local (conservar consultas/fragmentos cuando corresponda), dirigir rutas protegidas al acceso simulado y mantener las acciones no disponibles claramente como demostración. La búsqueda/autocompletado, modo cocina y navegación deben funcionar como simulación local, nunca llamar al backend de producción ni enviar credenciales. No reutilizar páginas antiguas como si fueran HTML de la revisión nueva.
4. Validar enlaces y scripts de la demo, mantener la audiencia existente, volver a comprobar el SHA de `main`, publicar y contrastar la revisión servida. Si el Site no puede completar algún paso, conservar la publicación funcional anterior.

## Reproducción local

Con la instancia de prueba y sus fixtures levantados, usar:

```sh
php tests/E2E/export-public-preview.php "$BASE_URL" "$(git rev-parse HEAD)" /tmp/fartura-public-preview
```

El directorio de salida no debe existir. Solo acepta `APP_ENV=test`, servidor HTTP local, UUID del editor sintético y base de pruebas dedicada (o el entorno CI aislado conocido). Las pruebas del sanitizador y validación de enlaces se ejecutan con `python3 -m unittest discover -s scripts -p 'test_public_preview_export.py'`. El artefacto es una entrada verificable para la demo, no una prueba de entrega, almacenamiento, accesibilidad o rendimiento reales.
